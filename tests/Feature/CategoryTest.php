<?php

use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

test('categories support authorized CRUD', function (): void {
    $admin = $this->administrator();
    $payload = ['name' => 'Test Category'];
    $response = $this->postJson('/api/v1/categories', $payload, $this->bearerHeaders($admin))->assertCreated()->assertJsonPath('data.slug', 'test-category');
    $id = $response->json('data.id');
    $this->getJson('/api/v1/categories/'.$id, $this->bearerHeaders($admin))->assertOk()->assertJsonPath('data.id', $id);
    $this->patchJson('/api/v1/categories/'.$id, ['name' => 'Renamed'], $this->bearerHeaders($admin))->assertOk()->assertJsonPath('data.name', 'Renamed')->assertJsonPath('data.slug', 'test-category');
    $this->deleteJson('/api/v1/categories/'.$id, [], $this->bearerHeaders($admin))->assertNoContent();
    $this->assertDatabaseMissing('categories', ['id' => $id]);
    $this->getJson('/api/v1/categories/'.$id, $this->bearerHeaders($admin))->assertNotFound();
});

test('categories require authentication for every operation', function (string $method, string $suffix): void {
    $model = Category::factory()->create();
    $this->json($method, '/api/v1/categories'.str_replace('{id}', (string) $model->id, $suffix))->assertUnauthorized();
})->with([['GET', ''], ['POST', ''], ['GET', '/{id}'], ['PATCH', '/{id}'], ['DELETE', '/{id}']]);

test('categories deny staff and inactive administrators every operation', function (string $method, string $suffix): void {
    $admin = $this->administrator();
    $staff = User::factory()->staff()->create();
    $model = Category::factory()->create();
    $uri = '/api/v1/categories'.str_replace('{id}', (string) $model->id, $suffix);
    $this->json($method, $uri, [], $this->bearerHeaders($staff))->assertForbidden();
    $admin->forceFill(['is_active' => false])->save();
    $this->json($method, $uri, [], $this->bearerHeaders($admin))->assertUnauthorized();
})->with([['GET', ''], ['POST', ''], ['GET', '/{id}'], ['PATCH', '/{id}'], ['DELETE', '/{id}']]);

test('categories respect individually delegated policy permissions', function (): void {
    $this->administrator();
    $reader = User::factory()->create();
    $reader->givePermissionTo('categories.view');
    $model = Category::factory()->create();
    $this->getJson('/api/v1/categories', $this->bearerHeaders($reader))->assertOk();
    $this->getJson('/api/v1/categories/'.$model->id, $this->bearerHeaders($reader))->assertOk();
    $this->deleteJson('/api/v1/categories/'.$model->id, [], $this->bearerHeaders($reader))->assertForbidden();
});

test('categories validate required fields and unique identifiers', function (): void {
    $admin = $this->administrator();
    $this->postJson('/api/v1/categories', [], $this->bearerHeaders($admin))->assertUnprocessable()->assertJsonValidationErrors(['name']);
    $payload = ['name' => 'Test Category'];
    $this->postJson('/api/v1/categories', $payload, $this->bearerHeaders($admin))->assertCreated();
    $this->postJson('/api/v1/categories', $payload, $this->bearerHeaders($admin))->assertUnprocessable()->assertJsonValidationErrors(['slug']);
    $model = Category::firstOrFail();
    $this->patchJson('/api/v1/categories/'.$model->id, ['name' => ''], $this->bearerHeaders($admin))->assertUnprocessable();
    $this->postJson('/api/v1/categories', $payload + ['unexpected' => true], $this->bearerHeaders($admin))->assertUnprocessable()->assertJsonValidationErrors(['unexpected']);
});

test('categories paginate deterministically and search by name', function (): void {
    $admin = $this->administrator();
    $models = Category::factory()->count(16)->create(['name' => 'Find Me']);
    Category::factory()->create(['name' => 'Other']);
    $this->getJson('/api/v1/categories', $this->bearerHeaders($admin))->assertOk()->assertJsonCount(15, 'data')->assertJsonPath('meta.per_page', 15)->assertJsonPath('meta.total', 17);
    $this->getJson('/api/v1/categories?search=find%20me&per_page=2&page=2', $this->bearerHeaders($admin))->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('meta.total', 16)->assertJsonPath('data.0.id', $models[2]->id);
    foreach (['per_page=101', 'per_page=0', 'page=0', 'search[]=bad'] as $query) {
        $this->getJson('/api/v1/categories?'.$query, $this->bearerHeaders($admin))->assertUnprocessable();
    }
});

test('categories return 404 for missing and malformed identifiers', function (): void {
    $admin = $this->administrator();
    foreach (['999999', 'invalid', '999999999999999999999999'] as $id) {
        foreach (['GET', 'PATCH', 'DELETE'] as $method) {
            $this->json($method, '/api/v1/categories/'.$id, [], $this->bearerHeaders($admin))->assertNotFound();
        }
    }
});

test('categories with products cannot be deleted', function (): void {
    $admin = $this->administrator();
    $category = Category::factory()->create();
    $product = Product::factory()->for($category)->create();
    $this->deleteJson('/api/v1/categories/'.$category->id, [], $this->bearerHeaders($admin))
        ->assertConflict()->assertJsonPath('message', 'Cannot delete a category that contains products.');
    $this->assertDatabaseHas('categories', ['id' => $category->id]);
    $this->assertDatabaseHas('products', ['id' => $product->id]);
});

test('category slugs may be explicitly assigned and changed without following name updates', function (): void {
    $admin = $this->administrator();
    $response = $this->postJson('/api/v1/categories', ['name' => 'Tools', 'slug' => 'custom-tools'], $this->bearerHeaders($admin))->assertCreated();
    $id = $response->json('data.id');
    $this->patchJson('/api/v1/categories/'.$id, ['slug' => 'new-tools'], $this->bearerHeaders($admin))->assertOk()->assertJsonPath('data.slug', 'new-tools');
    $other = Category::factory()->create();
    $this->patchJson('/api/v1/categories/'.$id, ['slug' => $other->slug], $this->bearerHeaders($admin))->assertUnprocessable()->assertJsonValidationErrors(['slug']);
    $this->postJson('/api/v1/categories', ['name' => 'Tools', 'slug' => 'INVALID SLUG'], $this->bearerHeaders($admin))->assertUnprocessable();
    $this->postJson('/api/v1/categories', ['name' => '!!!'], $this->bearerHeaders($admin))->assertUnprocessable();
});

test('catalog seeding preserves custom roles grants and staff boundaries', function (): void {
    $admin = $this->administrator();
    $custom = Role::create(['name' => 'catalog-reader', 'guard_name' => 'web']);
    $custom->givePermissionTo('products.view');
    $extra = Permission::create(['name' => 'custom.audit', 'guard_name' => 'web']);
    $adminRole = Role::findByName('admin', 'web');
    $adminRole->givePermissionTo($extra);
    $staffRole = Role::findByName('staff', 'web');
    $staffRole->givePermissionTo($extra);
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->seed(RolesAndPermissionsSeeder::class);
    expect($custom->fresh()->hasPermissionTo('products.view'))->toBeTrue();
    expect($adminRole->fresh()->hasPermissionTo('custom.audit'))->toBeTrue();
    expect($staffRole->fresh()->hasPermissionTo('custom.audit'))->toBeTrue();
    foreach (config('access.permissions') as $permission) {
        expect($adminRole->fresh()->hasPermissionTo($permission))->toBeTrue();
        if (str_starts_with($permission, 'categories.') || str_starts_with($permission, 'products.') || str_starts_with($permission, 'warehouses.')) {
            expect($staffRole->fresh()->hasPermissionTo($permission))->toBeFalse();
        }
    }
    expect(Permission::where('guard_name', '!=', 'web')->exists())->toBeFalse();
    $this->postJson('/api/v1/roles', ['name' => 'catalog-manager', 'permissions' => config('access.permissions')], $this->bearerHeaders($admin))->assertCreated()->assertJsonCount(count(config('access.permissions')), 'data.permissions');
});

test('categories enforce database uniqueness', function (): void {
    $model = Category::factory()->create();
    expect(fn () => DB::transaction(fn () => Category::factory()->create(['slug' => $model->slug])))
        ->toThrow(UniqueConstraintViolationException::class);
});

test('categories allow explicitly delegated write permissions', function (): void {
    $this->administrator();
    $writer = User::factory()->create();
    $writer->givePermissionTo(['categories.create', 'categories.update', 'categories.delete']);
    $payload = ['name' => 'Delegated'];
    $response = $this->postJson('/api/v1/categories', $payload, $this->bearerHeaders($writer))->assertCreated();
    $id = $response->json('data.id');
    $this->getJson('/api/v1/categories/'.$id, $this->bearerHeaders($writer))->assertForbidden();
    $this->patchJson('/api/v1/categories/'.$id, ['name' => 'Updated'], $this->bearerHeaders($writer))->assertOk();
    $this->deleteJson('/api/v1/categories/'.$id, [], $this->bearerHeaders($writer))->assertNoContent();
});
