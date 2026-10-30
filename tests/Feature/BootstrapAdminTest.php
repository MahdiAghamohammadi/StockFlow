<?php

use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('production seeding is idempotent and never creates a user account', function (): void {
    $this->seed(DatabaseSeeder::class);
    $this->seed(DatabaseSeeder::class);

    $this->assertDatabaseCount('users', 0);
    $this->assertDatabaseCount('roles', 2);
    $this->assertDatabaseCount('permissions', count(config('access.permissions')));
});

test('local bootstrap promotes only the first existing active user', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    $user = User::factory()->create(['email' => 'local@example.com']);
    app()->instance('env', 'local');

    $this->artisan('stockflow:bootstrap-admin', ['email' => ' LOCAL@EXAMPLE.COM '])->assertSuccessful();

    expect($user->fresh()->hasRole('admin', 'web'))->toBeTrue();
    $this->artisan('stockflow:bootstrap-admin', ['email' => 'local@example.com'])->assertFailed();
    $this->assertDatabaseCount('users', 1);
});

test('administrator bootstrap refuses non local environments', function (string $environment): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    $user = User::factory()->create();
    app()->instance('env', $environment);

    $this->artisan('stockflow:bootstrap-admin', ['email' => $user->email])->assertFailed();

    expect($user->fresh()->roles()->count())->toBe(0);
})->with(['production', 'staging', 'testing']);

test('local bootstrap refuses missing and inactive users', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    $user = User::factory()->inactive()->create();
    app()->instance('env', 'local');

    $this->artisan('stockflow:bootstrap-admin', ['email' => 'missing@example.com'])->assertFailed();
    $this->artisan('stockflow:bootstrap-admin', ['email' => $user->email])->assertFailed();

    expect($user->roles()->count())->toBe(0);
});
