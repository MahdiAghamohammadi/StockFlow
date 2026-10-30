<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\PersonalAccessToken;

uses(RefreshDatabase::class);

test('registration normalizes email and returns a single issuance token without privileges', function (): void {
    $response = $this->postJson('/api/v1/auth/register', [
        'name' => 'New User', 'email' => ' New.User@Example.com ',
        'password' => 'Valid-password-123', 'password_confirmation' => 'Valid-password-123',
    ]);

    $response->assertCreated()->assertJsonPath('data.user.email', 'new.user@example.com')
        ->assertJsonPath('data.user.is_active', true)->assertJsonPath('data.user.roles', [])
        ->assertJsonPath('data.user.permissions', [])->assertJsonPath('data.token_type', 'Bearer')
        ->assertExactJsonStructure(['data' => ['user' => ['id', 'name', 'email', 'is_active', 'roles', 'permissions'], 'token', 'token_type']]);
    $user = User::sole();
    expect(Hash::check('Valid-password-123', $user->password))->toBeTrue();
    expect($user->roles()->count())->toBe(0);
    expect(PersonalAccessToken::findToken($response->json('data.token'))->tokenable_id)->toBe($user->id);
    expect($user->tokens()->sole()->token)->not->toBe($response->json('data.token'));
    $this->getJson('/api/v1/auth/me', $this->tokenHeaders($response->json('data.token')))
        ->assertOk()->assertJsonPath('data.id', $user->id)
        ->assertExactJsonStructure(['data' => ['id', 'name', 'email', 'is_active', 'roles', 'permissions']]);
});

test('registration rejects case insensitive duplicate email with 422', function (): void {
    User::factory()->create(['email' => 'existing@example.com']);

    $this->postJson('/api/v1/auth/register', [
        'name' => 'Duplicate', 'email' => 'EXISTING@EXAMPLE.COM',
        'password' => 'Valid-password-123', 'password_confirmation' => 'Valid-password-123',
    ])->assertUnprocessable()->assertJsonValidationErrors(['email']);

    $this->assertDatabaseCount('users', 1);
    $this->assertDatabaseCount('personal_access_tokens', 0);
});

test('registration rejects privileged and unknown fields with 422', function (string $field, mixed $value): void {
    $this->postJson('/api/v1/auth/register', [
        'name' => 'Attacker', 'email' => 'attacker@example.com',
        'password' => 'Valid-password-123', 'password_confirmation' => 'Valid-password-123', $field => $value,
    ])->assertUnprocessable()->assertJsonValidationErrors([$field]);

    $this->assertDatabaseCount('users', 0);
})->with([
    'admin role' => ['roles', ['admin']], 'permission' => ['permissions', ['roles.assign']],
    'active flag' => ['is_active', false], 'empty role list' => ['roles', []],
    'verified email' => ['email_verified_at', now()->toDateTimeString()], 'unknown' => ['unexpected', true],
]);

test('registration rejects invalid input with 422', function (array $data, array $errors): void {
    $this->postJson('/api/v1/auth/register', $data)->assertUnprocessable()->assertJsonValidationErrors($errors);
})->with([
    'missing' => [[], ['name', 'email', 'password']],
    'invalid email and weak password' => [['name' => 'A', 'email' => 'bad', 'password' => 'short', 'password_confirmation' => 'different'], ['email', 'password']],
    'bcrypt byte limit' => [['name' => 'A', 'email' => 'a@example.com', 'password' => str_repeat('界', 30).'Aa1!', 'password_confirmation' => str_repeat('界', 30).'Aa1!'], ['password']],
]);

test('login normalizes email and issues a working bearer token', function (): void {
    $user = User::factory()->create(['email' => 'login@example.com']);

    $response = $this->postJson('/api/v1/auth/login', ['email' => ' LOGIN@EXAMPLE.COM ', 'password' => 'password']);

    $response->assertOk()->assertJsonPath('data.user.id', $user->id)->assertJsonPath('data.token_type', 'Bearer');
    $this->getJson('/api/v1/auth/me', $this->tokenHeaders($response->json('data.token')))->assertOk()->assertJsonPath('data.id', $user->id);
});

test('invalid credentials and inactive users return the same generic 401 message', function (string $email, string $password, bool $inactive): void {
    User::factory()->create(['email' => 'login@example.com', 'is_active' => ! $inactive]);

    $this->postJson('/api/v1/auth/login', compact('email', 'password'))
        ->assertUnauthorized()->assertJsonPath('message', 'The provided credentials are incorrect.')->assertJsonStructure(['message', 'request_id']);

    $this->assertDatabaseCount('personal_access_tokens', 0);
})->with([
    'unknown email' => ['unknown@example.com', 'password', false],
    'wrong password' => ['login@example.com', 'incorrect', false],
    'inactive account' => ['login@example.com', 'password', true],
]);

test('protected endpoints return 401 without authentication', function (string $method, string $uri): void {
    $this->json($method, $uri)->assertUnauthorized();
})->with([
    ['GET', '/api/v1/auth/me'], ['POST', '/api/v1/auth/logout'], ['GET', '/api/v1/users'],
    ['PATCH', '/api/v1/users/1'], ['PUT', '/api/v1/users/1/roles'], ['GET', '/api/v1/roles'],
    ['POST', '/api/v1/roles'], ['PUT', '/api/v1/roles/1'], ['DELETE', '/api/v1/roles/1'], ['GET', '/api/v1/permissions'],
]);

test('logout revokes only the current bearer token', function (): void {
    $user = User::factory()->create();
    $current = $user->createToken('current');
    $other = $user->createToken('other');

    $this->postJson('/api/v1/auth/logout', [], $this->tokenHeaders($current->plainTextToken))
        ->assertOk()->assertExactJson(['data' => ['message' => 'Logged out.']]);

    $this->assertDatabaseMissing('personal_access_tokens', ['id' => $current->accessToken->id]);
    $this->assertDatabaseHas('personal_access_tokens', ['id' => $other->accessToken->id]);
    $this->getJson('/api/v1/auth/me', $this->tokenHeaders($current->plainTextToken))->assertUnauthorized();
    $this->getJson('/api/v1/auth/me', $this->tokenHeaders($other->plainTextToken))->assertOk();
});

test('session authenticated logout never deletes tokens even when a bearer header is supplied', function (bool $withHeader): void {
    $user = User::factory()->create();
    $token = $user->createToken('keep');
    $this->actingAs($user->fresh(), 'web');

    $this->postJson('/api/v1/auth/logout', [], $withHeader ? ['Authorization' => 'Bearer '.$token->plainTextToken] : [])
        ->assertUnprocessable()->assertJsonValidationErrors(['token']);

    $this->assertDatabaseHas('personal_access_tokens', ['id' => $token->accessToken->id]);
})->with([false, true]);

test('inactive users cannot use previously issued tokens', function (): void {
    $user = User::factory()->inactive()->create();

    $this->getJson('/api/v1/auth/me', $this->bearerHeaders($user))->assertUnauthorized();
});

test('login is throttled with 429 after five requests for normalized email and IP', function (): void {
    for ($attempt = 0; $attempt < 5; $attempt++) {
        $this->postJson('/api/v1/auth/login', ['email' => 'LIMIT@EXAMPLE.COM', 'password' => 'wrong'])->assertUnauthorized();
    }
    $this->postJson('/api/v1/auth/login', ['email' => 'limit@example.com', 'password' => 'wrong'])
        ->assertTooManyRequests()->assertHeader('Retry-After');
});

test('registration is throttled with 429 after five requests from the same IP', function (): void {
    for ($attempt = 0; $attempt < 5; $attempt++) {
        $this->postJson('/api/v1/auth/register', [])->assertUnprocessable();
    }
    $this->postJson('/api/v1/auth/register', [])->assertTooManyRequests();
});

test('login rejects invalid input with 422', function (array $input): void {
    $this->postJson('/api/v1/auth/login', $input)->assertUnprocessable();
})->with([
    [[]], [['email' => 'invalid', 'password' => 'x']],
    [['email' => 'a@example.com', 'password' => str_repeat('x', 73)]],
    [['email' => 'a@example.com', 'password' => 'valid', 'roles' => []]],
]);

test('registration hashes password input even when it resembles a precomputed bcrypt hash', function (): void {
    $password = '$2y$04$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi';

    $this->postJson('/api/v1/auth/register', [
        'name' => 'Hash Input', 'email' => 'hash@example.com', 'password' => $password, 'password_confirmation' => $password,
    ])->assertCreated();

    $user = User::sole();
    expect($user->password)->not->toBe($password);
    expect(Hash::check($password, $user->password))->toBeTrue();
    $this->postJson('/api/v1/auth/login', ['email' => 'hash@example.com', 'password' => $password])->assertOk();
});
