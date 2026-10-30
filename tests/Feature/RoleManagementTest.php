<?php

use App\Models\User;
use App\Services\AccessManagementService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

test('administrator can create update list and delete a custom role with web guard', function (): void {
    $admin = $this->administrator();

    $created = $this->postJson('/api/v1/roles', ['name' => 'Auditor', 'permissions' => ['users.view']], $this->bearerHeaders($admin));

    $created->assertCreated()->assertExactJsonStructure(['data' => ['id', 'name', 'guard_name', 'permissions']])
        ->assertJsonPath('data.name', 'auditor')->assertJsonPath('data.guard_name', 'web')->assertJsonPath('data.permissions', ['users.view']);
    $id = $created->json('data.id');
    $this->assertDatabaseHas('roles', ['id' => $id, 'name' => 'auditor', 'guard_name' => 'web']);
    $this->putJson('/api/v1/roles/'.$id, ['name' => 'reviewer', 'permissions' => ['roles.view']], $this->bearerHeaders($admin))
        ->assertOk()->assertJsonPath('data.permissions', ['roles.view']);
    expect(Role::find($id)->hasPermissionTo('users.view', 'web'))->toBeFalse();
    expect(Role::find($id)->hasPermissionTo('roles.view', 'web'))->toBeTrue();
    $this->getJson('/api/v1/roles?per_page=1', $this->bearerHeaders($admin))->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('meta.total', 3);
    $this->deleteJson('/api/v1/roles/'.$id, [], $this->bearerHeaders($admin))->assertNoContent();
    $this->assertDatabaseMissing('roles', ['id' => $id]);
});

test('administrator can assign and explicitly remove a users roles', function (): void {
    $admin = $this->administrator();
    $user = User::factory()->create();
    $staff = Role::findByName('staff', 'web');

    $this->putJson('/api/v1/users/'.$user->id.'/roles', ['role_ids' => [$staff->id]], $this->bearerHeaders($admin))
        ->assertOk()->assertExactJson(['data' => ['user_id' => $user->id, 'role_ids' => [$staff->id]]]);
    expect($user->fresh()->hasPermissionTo('users.view', 'web'))->toBeTrue();
    $this->getJson('/api/v1/users', $this->bearerHeaders($user))->assertOk();
    $this->putJson('/api/v1/users/'.$user->id.'/roles', ['role_ids' => []], $this->bearerHeaders($admin))->assertOk();
    expect($user->fresh()->roles()->count())->toBe(0);
    $this->getJson('/api/v1/users', $this->bearerHeaders($user))->assertForbidden();
});

test('role assignment requires explicit roles.assign even if users.update is granted', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    $actor = User::factory()->create();
    $actor->givePermissionTo('users.update');
    $subject = User::factory()->create();

    $this->putJson('/api/v1/users/'.$subject->id.'/roles', ['role_ids' => []], $this->bearerHeaders($actor))->assertForbidden();
});

test('self role changes are forbidden even for administrators', function (): void {
    $admin = $this->administrator();

    $this->putJson('/api/v1/users/'.$admin->id.'/roles', ['role_ids' => []], $this->bearerHeaders($admin))->assertForbidden();

    expect($admin->fresh()->hasRole('admin', 'web'))->toBeTrue();
});

test('system roles cannot be deleted', function (string $name): void {
    $admin = $this->administrator();
    $role = Role::findByName($name, 'web');

    $this->deleteJson('/api/v1/roles/'.$role->id, [], $this->bearerHeaders($admin))->assertConflict();

    $this->assertDatabaseHas('roles', ['id' => $role->id]);
})->with(['admin', 'staff']);

test('system role permissions and names cannot be changed indirectly', function (): void {
    $admin = $this->administrator();
    $role = Role::findByName('admin', 'web');

    $this->putJson('/api/v1/roles/'.$role->id, ['name' => 'renamed', 'permissions' => []], $this->bearerHeaders($admin))->assertConflict();

    expect($role->fresh()->name)->toBe('admin');
    expect($role->fresh()->permissions->count())->toBe(count(config('access.permissions')));
});

test('last administrator role cannot be removed by another authorized user', function (): void {
    $admin = $this->administrator();
    $manager = User::factory()->create();
    $manager->givePermissionTo(config('access.permissions'));

    $this->putJson('/api/v1/users/'.$admin->id.'/roles', ['role_ids' => []], $this->bearerHeaders($manager))->assertConflict();

    expect($admin->fresh()->hasRole('admin', 'web'))->toBeTrue();
});

test('administrator can demote another administrator while one active administrator remains', function (): void {
    $admin = $this->administrator();
    $other = User::factory()->administrator()->create();

    $this->putJson('/api/v1/users/'.$other->id.'/roles', ['role_ids' => []], $this->bearerHeaders($admin))->assertOk();

    expect($other->fresh()->hasRole('admin', 'web'))->toBeFalse();
    expect($admin->fresh()->hasRole('admin', 'web'))->toBeTrue();
});

test('missing null invalid duplicate and foreign guard roles return 422 without changes', function (array $payload): void {
    $admin = $this->administrator();
    $user = User::factory()->staff()->create();

    $this->putJson('/api/v1/users/'.$user->id.'/roles', $payload, $this->bearerHeaders($admin))->assertUnprocessable();

    expect($user->fresh()->hasRole('staff', 'web'))->toBeTrue();
})->with([
    'missing' => [[]], 'null' => [['role_ids' => null]], 'unknown' => [['role_ids' => [99999]]],
    'wrong type' => [['role_ids' => ['admin']]], 'duplicates' => [['role_ids' => [1, 1]]],
]);

test('roles using another guard cannot be assigned', function (): void {
    $admin = $this->administrator();
    $user = User::factory()->create();
    $role = Role::create(['name' => 'api-admin', 'guard_name' => 'api']);

    $this->putJson('/api/v1/users/'.$user->id.'/roles', ['role_ids' => [$role->id]], $this->bearerHeaders($admin))->assertUnprocessable();
});

test('unknown permission names privileged fields and invalid role payloads return 422', function (array $payload): void {
    $admin = $this->administrator();

    $this->postJson('/api/v1/roles', $payload, $this->bearerHeaders($admin))->assertUnprocessable();

    $this->assertDatabaseCount('roles', 2);
})->with([
    'missing' => [[]], 'reserved name' => [['name' => 'ADMIN', 'permissions' => []]],
    'unknown permission' => [['name' => 'custom', 'permissions' => ['unknown.permission']]],
    'guard injection' => [['name' => 'custom', 'permissions' => [], 'guard_name' => 'api']],
    'duplicate permission' => [['name' => 'custom', 'permissions' => ['users.view', 'users.view']]],
    'missing permissions' => [['name' => 'custom']],
    'literal wildcard field' => [['name' => 'custom', 'permissions' => [], 'permissions.*' => ['roles.assign']]],
    'associative permissions' => [['name' => 'custom', 'permissions' => ['unexpected' => 'users.view']]], 'invalid name' => [['name' => 'bad name', 'permissions' => []]],
]);

test('duplicate normalized role names return 422', function (): void {
    $admin = $this->administrator();
    Role::create(['name' => 'reviewer', 'guard_name' => 'web']);

    $this->postJson('/api/v1/roles', ['name' => 'REVIEWER', 'permissions' => []], $this->bearerHeaders($admin))
        ->assertUnprocessable()->assertJsonValidationErrors(['name']);
});

test('delegated managers cannot grant permissions they do not hold', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    $manager = User::factory()->create();
    $manager->givePermissionTo(['roles.create', 'roles.update', 'roles.assign']);
    $target = User::factory()->create();
    $role = Role::create(['name' => 'privileged', 'guard_name' => 'web']);
    $role->givePermissionTo('users.update');

    $this->postJson('/api/v1/roles', ['name' => 'escalation', 'permissions' => ['users.update']], $this->bearerHeaders($manager))->assertForbidden();
    $this->putJson('/api/v1/roles/'.$role->id, ['name' => 'changed', 'permissions' => ['roles.assign']], $this->bearerHeaders($manager))->assertForbidden();
    $this->putJson('/api/v1/users/'.$target->id.'/roles', ['role_ids' => [$role->id]], $this->bearerHeaders($manager))->assertForbidden();

    $this->assertDatabaseMissing('roles', ['name' => 'escalation']);
    expect($role->fresh()->name)->toBe('privileged');
    expect($target->roles()->count())->toBe(0);
});

test('only an administrator may assign the admin role even if all permissions were delegated', function (): void {
    $admin = $this->administrator();
    $manager = User::factory()->create();
    $manager->givePermissionTo(config('access.permissions'));
    $target = User::factory()->create();

    $this->putJson('/api/v1/users/'.$target->id.'/roles', ['role_ids' => [Role::findByName('admin', 'web')->id]], $this->bearerHeaders($manager))->assertForbidden();
    $this->putJson('/api/v1/users/'.$target->id.'/roles', ['role_ids' => [Role::findByName('admin', 'web')->id]], $this->bearerHeaders($admin))->assertOk();

    expect($target->fresh()->hasRole('admin', 'web'))->toBeTrue();
});

test('permission listing is authorized paginated and server controlled', function (): void {
    $admin = $this->administrator();

    $this->getJson('/api/v1/permissions?per_page=3', $this->bearerHeaders($admin))->assertOk()->assertJsonCount(3, 'data')->assertJsonPath('meta.total', count(config('access.permissions')))
        ->assertJsonStructure(['data' => ['*' => ['id', 'name', 'guard_name']], 'links', 'meta']);
    expect(Permission::pluck('name')->sort()->values()->all())->toBe(collect(config('access.permissions'))->sort()->values()->all());
    $this->postJson('/api/v1/permissions', ['name' => 'new'], $this->bearerHeaders($admin))->assertMethodNotAllowed();
});

test('role permission changes affect previously issued bearer tokens', function (): void {
    $admin = $this->administrator();
    $user = User::factory()->create();
    $role = Role::create(['name' => 'reader', 'guard_name' => 'web']);
    $role->givePermissionTo('users.view');
    $user->assignRole($role);
    $token = $user->createToken('existing')->plainTextToken;

    $this->getJson('/api/v1/users', $this->tokenHeaders($token))->assertOk();
    $this->putJson('/api/v1/roles/'.$role->id, ['name' => 'reader', 'permissions' => []], $this->bearerHeaders($admin))->assertOk();
    $this->getJson('/api/v1/users', $this->tokenHeaders($token))->assertForbidden();
});

test('role policies require each explicit action permission', function (string $ability, string $permission): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    $actor = User::factory()->create();
    $role = Role::create(['name' => 'custom', 'guard_name' => 'web']);

    expect(Gate::forUser($actor)->allows($ability, $role))->toBeFalse();
    $actor->givePermissionTo($permission);
    expect(Gate::forUser($actor->fresh())->allows($ability, $role))->toBeTrue();
})->with([['viewAny', 'roles.view'], ['create', 'roles.create'], ['update', 'roles.update'], ['delete', 'roles.delete']]);

test('normal users cannot update or delete roles', function (string $method): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    $user = User::factory()->create();
    $role = Role::create(['name' => 'custom', 'guard_name' => 'web']);

    $this->json($method, '/api/v1/roles/'.$role->id, ['name' => 'changed', 'permissions' => []], $this->bearerHeaders($user))->assertForbidden();

    expect($role->fresh()->name)->toBe('custom');
})->with(['PUT', 'DELETE']);

test('invalid route identifiers return 404 instead of PostgreSQL cast errors', function (string $resource, string $id): void {
    $admin = $this->administrator();

    $this->deleteJson('/api/v1/'.$resource.'/'.$id, [], $this->bearerHeaders($admin))->assertNotFound();
})->with([
    ['roles', 'invalid'], ['roles', '999999999999999999999999'],
]);

test('management reauthorization discards permissions cached before another writer revoked them', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    $role = Role::create(['name' => 'role-manager', 'guard_name' => 'web']);
    $role->givePermissionTo('roles.create');
    $manager = User::factory()->create();
    $manager->assignRole($role);
    expect(Gate::forUser($manager->fresh())->allows('create', Role::class))->toBeTrue();
    DB::table('role_has_permissions')->where('role_id', $role->id)->delete();

    expect(fn () => app(AccessManagementService::class)->createRole($manager, ['name' => 'unauthorized', 'permissions' => []]))
        ->toThrow(AuthorizationException::class);

    $this->assertDatabaseMissing('roles', ['name' => 'unauthorized']);
});
