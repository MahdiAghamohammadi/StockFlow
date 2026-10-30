<?php

use App\Models\User;
use App\Services\AccessManagementService;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\FileStore;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $directory = sys_get_temp_dir().'/stockflow-permission-cache-'.bin2hex(random_bytes(12));
    config(['cache.default' => 'file', 'cache.stores.file.path' => $directory]);
    $this->beforeApplicationDestroyed(fn () => (new Filesystem)->deleteDirectory($directory));
});

test('permission mappings use only the array store when the application cache is persistent', function (): void {
    $admin = $this->administrator();
    $registrar = app(PermissionRegistrar::class);
    $key = config('permission.cache.key');
    Cache::store()->put('unrelated-marker', 'preserved', 60);
    $oldSharedPayload = ['legacy-shared-entry' => true];
    Cache::store()->put($key, $oldSharedPayload, 60);

    expect(Gate::forUser($admin->fresh())->allows('create', Role::class))->toBeTrue();

    expect(config('permission.cache.store'))->toBe('array');
    expect(Cache::store()->getStore())->toBeInstanceOf(FileStore::class);
    expect($registrar->getCacheStore())->toBeInstanceOf(ArrayStore::class);
    expect($registrar->getCacheRepository()->has($key))->toBeTrue();
    expect(Cache::store()->get($key))->toBe($oldSharedPayload);
    expect(Cache::store()->get('unrelated-marker'))->toBe('preserved');
});

test('role permission revocation is visible to an existing token in a fresh application context', function (): void {
    $admin = $this->administrator();
    $reader = User::factory()->create();
    $role = Role::create(['name' => 'reader', 'guard_name' => 'web']);
    $role->givePermissionTo('users.view');
    $reader->assignRole($role);
    $token = $reader->createToken('existing')->plainTextToken;
    $this->getJson('/api/v1/users', $this->tokenHeaders($token))->assertOk();
    app(AccessManagementService::class)->updateRole($admin, $role, ['name' => 'reader', 'permissions' => []]);
    $pdo = DB::connection()->getPdo();
    $oldStore = app(PermissionRegistrar::class)->getCacheStore();

    /** A fresh container shares only the isolated test PDO, preserving uncommitted fixtures. */
    $this->refreshApplication();
    DB::connection()->setPdo($pdo);

    expect(app(PermissionRegistrar::class)->getCacheStore())->not->toBe($oldStore);
    $this->getJson('/api/v1/users', $this->tokenHeaders($token))->assertForbidden();
});

test('a late permission-cache publication stays in the old context and never reaches the persistent cache', function (): void {
    $admin = $this->administrator();
    $reader = User::factory()->create();
    $role = Role::create(['name' => 'reader', 'guard_name' => 'web']);
    $role->givePermissionTo('users.view');
    $reader->assignRole($role);
    $token = $reader->createToken('existing')->plainTextToken;
    $this->getJson('/api/v1/users', $this->tokenHeaders($token))->assertOk();
    $oldStore = app(PermissionRegistrar::class)->getCacheStore();
    $key = config('permission.cache.key');
    $oldPayload = $oldStore->get($key);
    expect($oldPayload)->toBeArray();
    $directory = config('cache.stores.file.path');
    Cache::store()->put('unrelated-marker', 'preserved', 60);
    app(AccessManagementService::class)->updateRole($admin, $role, ['name' => 'reader', 'permissions' => []]);
    $pdo = DB::connection()->getPdo();

    $this->refreshApplication();
    DB::connection()->setPdo($pdo);
    config(['cache.default' => 'file', 'cache.stores.file.path' => $directory]);
    $oldStore->put($key, $oldPayload, 3600);

    expect($oldStore->get($key))->toBe($oldPayload);
    expect(Cache::store()->has($key))->toBeFalse();
    expect(Cache::store()->get('unrelated-marker'))->toBe('preserved');
    expect(app(PermissionRegistrar::class)->getCacheRepository()->has($key))->toBeFalse();
    $this->getJson('/api/v1/users', $this->tokenHeaders($token))->assertForbidden();
    expect(Cache::store()->has($key))->toBeFalse();
});

test('rolled-back permission changes do not survive into a fresh application context', function (): void {
    $admin = $this->administrator();
    $reader = User::factory()->create();
    $role = Role::create(['name' => 'reader', 'guard_name' => 'web']);
    $role->givePermissionTo('users.view');
    $reader->assignRole($role);
    $token = $reader->createToken('existing')->plainTextToken;
    $this->getJson('/api/v1/users', $this->tokenHeaders($token))->assertOk();

    expect(function () use ($admin, $role, $reader): void {
        DB::transaction(function () use ($admin, $role, $reader): void {
            app(AccessManagementService::class)->updateRole($admin, $role, ['name' => 'reader', 'permissions' => []]);
            expect(Gate::forUser($reader->fresh())->allows('viewAny', User::class))->toBeFalse();
            throw new RuntimeException('Roll back the isolated test mutation.');
        });
    })->toThrow(RuntimeException::class, 'Roll back the isolated test mutation.');
    $pdo = DB::connection()->getPdo();

    $this->refreshApplication();
    DB::connection()->setPdo($pdo);

    $this->getJson('/api/v1/users', $this->tokenHeaders($token))->assertOk();
    expect(Role::find($role->id)->hasPermissionTo('users.view', 'web'))->toBeTrue();
});
