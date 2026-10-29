<?php

use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

test('administrator lists paginated users through real Sanctum tokens with web permissions', function (): void {
    $admin = $this->administrator();
    User::factory()->count(3)->create();

    $response = $this->getJson('/api/v1/users?per_page=2&page=2', $this->bearerHeaders($admin));

    $response->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('meta.total', 4)
        ->assertJsonPath('meta.current_page', 2)->assertJsonPath('meta.per_page', 2)
        ->assertExactJsonStructure(['data' => ['*' => ['id', 'name', 'email', 'is_active', 'roles', 'permissions']], 'links' => ['first', 'last', 'prev', 'next'], 'meta' => ['current_page', 'from', 'last_page', 'links', 'path', 'per_page', 'to', 'total']]);
    $this->getJson('/api/v1/auth/me', $this->bearerHeaders($admin))->assertOk()
        ->assertJsonPath('data.roles', ['admin'])->assertJsonPath('data.permissions', collect(config('access.permissions'))->sort()->values()->all());
});

test('administrator can view and update a user without changing credentials or roles', function (): void {
    $admin = $this->administrator();
    $user = User::factory()->create();
    $password = $user->password;

    $this->getJson('/api/v1/users/'.$user->id, $this->bearerHeaders($admin))->assertOk()->assertJsonPath('data.id', $user->id);
    $this->patchJson('/api/v1/users/'.$user->id, ['name' => 'Updated Name', 'email' => ' UPDATED@EXAMPLE.COM '], $this->bearerHeaders($admin))
        ->assertOk()->assertJsonPath('data.name', 'Updated Name')->assertJsonPath('data.email', 'updated@example.com');

    $this->assertDatabaseHas('users', ['id' => $user->id, 'email' => 'updated@example.com', 'email_verified_at' => null]);
    expect($user->fresh()->password)->toBe($password);
    expect($user->roles()->count())->toBe(0);
});

test('normal users receive 403 for management endpoints', function (string $method, string $uri): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    $user = User::factory()->create();

    $this->json($method, str_replace('{id}', (string) $user->id, $uri), [], $this->bearerHeaders($user))->assertForbidden();
})->with([
    ['GET', '/api/v1/users'], ['GET', '/api/v1/users/{id}'], ['PATCH', '/api/v1/users/{id}'],
    ['PUT', '/api/v1/users/{id}/roles'], ['GET', '/api/v1/roles'], ['POST', '/api/v1/roles'], ['GET', '/api/v1/permissions'],
]);

test('staff can view users but cannot update them or escalate privileges', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    $staff = User::factory()->staff()->create();
    $target = User::factory()->create();

    $this->getJson('/api/v1/users', $this->bearerHeaders($staff))->assertOk();
    $this->patchJson('/api/v1/users/'.$target->id, ['name' => 'Changed'], $this->bearerHeaders($staff))->assertForbidden();
    $this->putJson('/api/v1/users/'.$target->id.'/roles', ['role_ids' => [Role::findByName('admin', 'web')->id]], $this->bearerHeaders($staff))->assertForbidden();
    $this->postJson('/api/v1/roles', ['name' => 'escalate', 'permissions' => ['roles.assign']], $this->bearerHeaders($staff))->assertForbidden();

    expect($staff->fresh()->getRoleNames()->all())->toBe(['staff']);
    expect($target->roles()->count())->toBe(0);
});

test('privileged fields cannot be changed through user updates even by administrators', function (string $field, mixed $value): void {
    $admin = $this->administrator();
    $user = User::factory()->create();
    $original = $user->fresh()->getAttributes();

    $this->patchJson('/api/v1/users/'.$user->id, ['name' => 'Attempted Change', $field => $value], $this->bearerHeaders($admin))
        ->assertUnprocessable()->assertJsonValidationErrors([$field]);

    expect($user->fresh()->getAttributes())->toBe($original);
    expect($user->roles()->count())->toBe(0);
})->with([
    ['roles', ['admin']], ['permissions', ['roles.assign']], ['password', 'Changed-password-123'],
    ['email_verified_at', '2026-01-01'], ['remember_token', 'attacker'], ['guard_name', 'web'], ['id', 999],
]);

test('user update validates duplicate normalized email and invalid fields with 422', function (): void {
    $admin = $this->administrator();
    $user = User::factory()->create();

    $this->patchJson('/api/v1/users/'.$user->id, ['email' => strtoupper($admin->email), 'name' => '', 'is_active' => 'invalid'], $this->bearerHeaders($admin))
        ->assertUnprocessable()->assertJsonValidationErrors(['email', 'name', 'is_active']);
});

test('invalid pagination returns 422', function (string $query): void {
    $admin = $this->administrator();

    $this->getJson('/api/v1/users?'.$query, $this->bearerHeaders($admin))->assertUnprocessable();
})->with(['per_page=101', 'per_page=0', 'page=0', 'page=invalid']);

test('last active administrator cannot be deactivated', function (): void {
    $admin = $this->administrator();

    $this->patchJson('/api/v1/users/'.$admin->id, ['is_active' => false], $this->bearerHeaders($admin))
        ->assertConflict()->assertJsonPath('message', 'The last active administrator cannot be removed or deactivated.');

    expect($admin->fresh()->is_active)->toBeTrue();
});

test('another active administrator permits deactivation and all subject tokens are revoked', function (): void {
    $admin = $this->administrator();
    $other = User::factory()->administrator()->create();
    $token = $other->createToken('old');

    $this->patchJson('/api/v1/users/'.$other->id, ['is_active' => false], $this->bearerHeaders($admin))->assertOk()->assertJsonPath('data.is_active', false);

    expect($other->fresh()->is_active)->toBeFalse();
    $this->assertDatabaseMissing('personal_access_tokens', ['id' => $token->accessToken->id]);
    $this->getJson('/api/v1/auth/me', $this->tokenHeaders($token->plainTextToken))->assertUnauthorized();
});

test('an inactive administrator does not satisfy last active administrator protection', function (): void {
    $admin = $this->administrator();
    User::factory()->administrator()->inactive()->create();

    $this->patchJson('/api/v1/users/'.$admin->id, ['is_active' => false], $this->bearerHeaders($admin))->assertConflict();
});

test('user policy grants only the corresponding explicit permissions', function (string $ability, string $permission): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    $actor = User::factory()->create();
    $subject = User::factory()->create();

    expect(Gate::forUser($actor)->allows($ability, $subject))->toBeFalse();
    $actor->givePermissionTo($permission);
    expect(Gate::forUser($actor->fresh())->allows($ability, $subject))->toBeTrue();
})->with([['view', 'users.view'], ['update', 'users.update'], ['assignRoles', 'roles.assign']]);

test('invalid user identifiers return 404', function (string $id): void {
    $admin = $this->administrator();

    $this->getJson('/api/v1/users/'.$id, $this->bearerHeaders($admin))->assertNotFound();
})->with(['invalid', '999999999999999999999999']);

test('unseeded installations still deny unauthorized user management with 403', function (): void {
    $user = User::factory()->create();

    $this->getJson('/api/v1/users', $this->bearerHeaders($user))->assertForbidden();
});
