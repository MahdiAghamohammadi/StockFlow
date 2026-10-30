<?php

use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

test('products support authorized CRUD', function (): void {
    $admin = $this->administrator();
    $payload = ['name' => 'Test Product', 'sku' => ' ab-123 ', 'price' => '1234567890123.45', 'category_id' => Category::factory()->create()->id];
    $response = $this->postJson('/api/v1/products', $payload, $this->bearerHeaders($admin))->assertCreated()->assertJsonPath('data.sku', 'AB-123');
    $id = $response->json('data.id');
    $response->assertJsonPath('data.is_active', true);
    $response->assertJsonPath('data.price', '1234567890123.45')->assertJsonPath('data.category.id', $payload['category_id']);
    expect(Product::findOrFail($id)->category->id)->toBe($payload['category_id']);
    $this->getJson('/api/v1/products/'.$id, $this->bearerHeaders($admin))->assertOk()->assertJsonPath('data.id', $id);
    $this->patchJson('/api/v1/products/'.$id, ['name' => 'Renamed'], $this->bearerHeaders($admin))->assertOk()->assertJsonPath('data.name', 'Renamed')->assertJsonPath('data.sku', 'AB-123');
    $this->patchJson('/api/v1/products/'.$id, ['is_active' => false], $this->bearerHeaders($admin))->assertOk()->assertJsonPath('data.is_active', false);
    $this->deleteJson('/api/v1/products/'.$id, [], $this->bearerHeaders($admin))->assertNoContent();
    $this->assertDatabaseMissing('products', ['id' => $id]);
    $this->getJson('/api/v1/products/'.$id, $this->bearerHeaders($admin))->assertNotFound();
});

test('products require authentication for every operation', function (string $method, string $suffix): void {
    $model = Product::factory()->create();
    $this->json($method, '/api/v1/products'.str_replace('{id}', (string) $model->id, $suffix))->assertUnauthorized();
})->with([['GET', ''], ['POST', ''], ['GET', '/{id}'], ['PATCH', '/{id}'], ['DELETE', '/{id}']]);

test('products deny staff and inactive administrators every operation', function (string $method, string $suffix): void {
    $admin = $this->administrator();
    $staff = User::factory()->staff()->create();
    $model = Product::factory()->create();
    $uri = '/api/v1/products'.str_replace('{id}', (string) $model->id, $suffix);
    $this->json($method, $uri, [], $this->bearerHeaders($staff))->assertForbidden();
    $admin->forceFill(['is_active' => false])->save();
    $this->json($method, $uri, [], $this->bearerHeaders($admin))->assertUnauthorized();
})->with([['GET', ''], ['POST', ''], ['GET', '/{id}'], ['PATCH', '/{id}'], ['DELETE', '/{id}']]);

test('products respect individually delegated policy permissions', function (): void {
    $this->administrator();
    $reader = User::factory()->create();
    $reader->givePermissionTo('products.view');
    $model = Product::factory()->create();
    $this->getJson('/api/v1/products', $this->bearerHeaders($reader))->assertOk();
    $this->getJson('/api/v1/products/'.$model->id, $this->bearerHeaders($reader))->assertOk();
    $this->deleteJson('/api/v1/products/'.$model->id, [], $this->bearerHeaders($reader))->assertForbidden();
});

test('products validate required fields and unique identifiers', function (): void {
    $admin = $this->administrator();
    $this->postJson('/api/v1/products', [], $this->bearerHeaders($admin))->assertUnprocessable()->assertJsonValidationErrors(['name']);
    $payload = ['name' => 'Test Product', 'sku' => ' ab-123 ', 'price' => '1234567890123.45', 'category_id' => Category::factory()->create()->id];
    $this->postJson('/api/v1/products', $payload, $this->bearerHeaders($admin))->assertCreated();
    $this->postJson('/api/v1/products', $payload, $this->bearerHeaders($admin))->assertUnprocessable()->assertJsonValidationErrors(['sku']);
    $model = Product::firstOrFail();
    $this->patchJson('/api/v1/products/'.$model->id, ['name' => ''], $this->bearerHeaders($admin))->assertUnprocessable();
    $this->postJson('/api/v1/products', $payload + ['unexpected' => true], $this->bearerHeaders($admin))->assertUnprocessable()->assertJsonValidationErrors(['unexpected']);
});

test('products paginate deterministically and search by name', function (): void {
    $admin = $this->administrator();
    $models = Product::factory()->count(16)->create(['name' => 'Find Me']);
    Product::factory()->create(['name' => 'Other']);
    $this->getJson('/api/v1/products', $this->bearerHeaders($admin))->assertOk()->assertJsonCount(15, 'data')->assertJsonPath('meta.per_page', 15)->assertJsonPath('meta.total', 17);
    $this->getJson('/api/v1/products?search=find%20me&per_page=2&page=2', $this->bearerHeaders($admin))->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('meta.total', 16)->assertJsonPath('data.0.id', $models[2]->id);
    foreach (['per_page=101', 'per_page=0', 'page=0', 'search[]=bad'] as $query) {
        $this->getJson('/api/v1/products?'.$query, $this->bearerHeaders($admin))->assertUnprocessable();
    }
});

test('products return 404 for missing and malformed identifiers', function (): void {
    $admin = $this->administrator();
    foreach (['999999', 'invalid', '999999999999999999999999'] as $id) {
        foreach (['GET', 'PATCH', 'DELETE'] as $method) {
            $this->json($method, '/api/v1/products/'.$id, [], $this->bearerHeaders($admin))->assertNotFound();
        }
    }
});

test('products reject changes to immutable sku even when unchanged', function (): void {
    $admin = $this->administrator();
    $model = Product::factory()->create();
    foreach (['CHANGED', $model->sku, null, ''] as $value) {
        $this->patchJson('/api/v1/products/'.$model->id, ['sku' => $value], $this->bearerHeaders($admin))->assertUnprocessable()->assertJsonValidationErrors(['sku']);
    }
    expect($model->fresh()->sku)->toBe($model->sku);
});

test('products filter active status and validate it', function (): void {
    $admin = $this->administrator();
    Product::factory()->count(2)->create(['is_active' => true]);
    $inactive = Product::factory()->create(['is_active' => false]);
    $this->getJson('/api/v1/products?is_active=0', $this->bearerHeaders($admin))->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $inactive->id);
    $this->getJson('/api/v1/products?is_active=1', $this->bearerHeaders($admin))->assertOk()->assertJsonCount(2, 'data');
    $this->getJson('/api/v1/products?is_active=invalid', $this->bearerHeaders($admin))->assertUnprocessable();
});

test('product prices require nonnegative decimal strings within decimal 15 2', function (mixed $price): void {
    $admin = $this->administrator();
    $category = Category::factory()->create();
    $payload = ['name' => 'Product', 'sku' => 'PRICE-TEST', 'category_id' => $category->id, 'price' => $price];
    $this->postJson('/api/v1/products', $payload, $this->bearerHeaders($admin))->assertUnprocessable()->assertJsonValidationErrors(['price']);
    $product = Product::factory()->create();
    $this->patchJson('/api/v1/products/'.$product->id, ['price' => $price], $this->bearerHeaders($admin))->assertUnprocessable()->assertJsonValidationErrors(['price']);
})->with(['negative' => ['-0.01'], 'precision' => ['1.001'], 'overflow' => ['10000000000000.00'], 'exponent' => ['1e2'], 'float' => [1.25], 'integer' => [2], 'null' => [null], 'array' => [[]]]);

test('product price serialization keeps two decimal digits including zero', function (string $price, string $expected): void {
    $admin = $this->administrator();
    $product = Product::factory()->create();
    $this->patchJson('/api/v1/products/'.$product->id, ['price' => $price], $this->bearerHeaders($admin))->assertOk()->assertJsonPath('data.price', $expected);
    expect($product->fresh()->price)->toBe($expected);
})->with([['0', '0.00'], ['1.2', '1.20'], ['9999999999999.99', '9999999999999.99']]);

test('products validate and filter category relationships', function (): void {
    $admin = $this->administrator();
    $category = Category::factory()->create();
    $product = Product::factory()->for($category)->create();
    Product::factory()->create();
    $this->getJson('/api/v1/products?category_id='.$category->id, $this->bearerHeaders($admin))->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.category.id', $category->id);
    $this->patchJson('/api/v1/products/'.$product->id, ['category_id' => 999999], $this->bearerHeaders($admin))->assertUnprocessable()->assertJsonValidationErrors(['category_id']);
    $other = Category::factory()->create();
    $this->patchJson('/api/v1/products/'.$product->id, ['category_id' => $other->id], $this->bearerHeaders($admin))->assertOk()->assertJsonPath('data.category.id', $other->id);
    $this->getJson('/api/v1/products?category_id=invalid', $this->bearerHeaders($admin))->assertUnprocessable();
});

test('products enforce database uniqueness', function (): void {
    $model = Product::factory()->create();
    expect(fn () => DB::transaction(fn () => Product::factory()->create(['sku' => $model->sku])))
        ->toThrow(UniqueConstraintViolationException::class);
});

test('products validate identifiers and active flags', function (): void {
    $admin = $this->administrator();
    $payload = Product::factory()->make()->only(['name', 'sku', 'is_active']);
    $payload['category_id'] = Category::factory()->create()->id;
    $payload['price'] = '1.00';
    foreach (['bad code', '', null, str_repeat('A', 65)] as $value) {
        $this->postJson('/api/v1/products', array_replace($payload, ['sku' => $value]), $this->bearerHeaders($admin))->assertUnprocessable()->assertJsonValidationErrors(['sku']);
    }
    $this->postJson('/api/v1/products', array_replace($payload, ['is_active' => 'invalid']), $this->bearerHeaders($admin))->assertUnprocessable()->assertJsonValidationErrors(['is_active']);
});

test('products allow explicitly delegated write permissions', function (): void {
    $this->administrator();
    $writer = User::factory()->create();
    $writer->givePermissionTo(['products.create', 'products.update', 'products.delete']);
    $payload = ['name' => 'Delegated', 'sku' => 'DELEGATED', 'category_id' => Category::factory()->create()->id, 'price' => '1.00'];
    $response = $this->postJson('/api/v1/products', $payload, $this->bearerHeaders($writer))->assertCreated();
    $id = $response->json('data.id');
    $this->getJson('/api/v1/products/'.$id, $this->bearerHeaders($writer))->assertForbidden();
    $this->patchJson('/api/v1/products/'.$id, ['name' => 'Updated'], $this->bearerHeaders($writer))->assertOk();
    $this->deleteJson('/api/v1/products/'.$id, [], $this->bearerHeaders($writer))->assertNoContent();
});

test('product database constraints reject negative prices and missing categories', function (): void {
    $product = Product::factory()->create();
    expect(fn () => DB::transaction(fn () => $product->update(['price' => '-0.01'])))
        ->toThrow(QueryException::class);
    expect(fn () => DB::transaction(fn () => Product::factory()->create(['category_id' => 999999])))
        ->toThrow(QueryException::class);
});
