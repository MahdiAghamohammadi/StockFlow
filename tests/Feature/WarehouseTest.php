<?php

use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

test('warehouses support authorized CRUD', function (): void {
    $admin = $this->administrator();
    $payload = ['name' => 'Test Warehouse', 'code' => ' wh-123 '];
    $response = $this->postJson('/api/v1/warehouses', $payload, $this->bearerHeaders($admin))->assertCreated()->assertJsonPath('data.code', 'WH-123');
    $id = $response->json('data.id');
    $response->assertJsonPath('data.is_active', true);
    $this->getJson('/api/v1/warehouses/'.$id, $this->bearerHeaders($admin))->assertOk()->assertJsonPath('data.id', $id);
    $this->patchJson('/api/v1/warehouses/'.$id, ['name' => 'Renamed'], $this->bearerHeaders($admin))->assertOk()->assertJsonPath('data.name', 'Renamed')->assertJsonPath('data.code', 'WH-123');
    $this->patchJson('/api/v1/warehouses/'.$id, ['is_active' => false], $this->bearerHeaders($admin))->assertOk()->assertJsonPath('data.is_active', false);
    $this->deleteJson('/api/v1/warehouses/'.$id, [], $this->bearerHeaders($admin))->assertNoContent();
    $this->assertDatabaseMissing('warehouses', ['id' => $id]);
    $this->getJson('/api/v1/warehouses/'.$id, $this->bearerHeaders($admin))->assertNotFound();
});

test('warehouses require authentication for every operation', function (string $method, string $suffix): void {
    $model = Warehouse::factory()->create();
    $this->json($method, '/api/v1/warehouses'.str_replace('{id}', (string) $model->id, $suffix))->assertUnauthorized();
})->with([['GET', ''], ['POST', ''], ['GET', '/{id}'], ['PATCH', '/{id}'], ['DELETE', '/{id}']]);

test('warehouses deny staff and inactive administrators every operation', function (string $method, string $suffix): void {
    $admin = $this->administrator();
    $staff = User::factory()->staff()->create();
    $model = Warehouse::factory()->create();
    $uri = '/api/v1/warehouses'.str_replace('{id}', (string) $model->id, $suffix);
    $this->json($method, $uri, [], $this->bearerHeaders($staff))->assertForbidden();
    $admin->forceFill(['is_active' => false])->save();
    $this->json($method, $uri, [], $this->bearerHeaders($admin))->assertUnauthorized();
})->with([['GET', ''], ['POST', ''], ['GET', '/{id}'], ['PATCH', '/{id}'], ['DELETE', '/{id}']]);

test('warehouses respect individually delegated policy permissions', function (): void {
    $this->administrator();
    $reader = User::factory()->create();
    $reader->givePermissionTo('warehouses.view');
    $model = Warehouse::factory()->create();
    $this->getJson('/api/v1/warehouses', $this->bearerHeaders($reader))->assertOk();
    $this->getJson('/api/v1/warehouses/'.$model->id, $this->bearerHeaders($reader))->assertOk();
    $this->deleteJson('/api/v1/warehouses/'.$model->id, [], $this->bearerHeaders($reader))->assertForbidden();
});

test('warehouses validate required fields and unique identifiers', function (): void {
    $admin = $this->administrator();
    $this->postJson('/api/v1/warehouses', [], $this->bearerHeaders($admin))->assertUnprocessable()->assertJsonValidationErrors(['name']);
    $payload = ['name' => 'Test Warehouse', 'code' => ' wh-123 '];
    $this->postJson('/api/v1/warehouses', $payload, $this->bearerHeaders($admin))->assertCreated();
    $this->postJson('/api/v1/warehouses', $payload, $this->bearerHeaders($admin))->assertUnprocessable()->assertJsonValidationErrors(['code']);
    $model = Warehouse::firstOrFail();
    $this->patchJson('/api/v1/warehouses/'.$model->id, ['name' => ''], $this->bearerHeaders($admin))->assertUnprocessable();
    $this->postJson('/api/v1/warehouses', $payload + ['unexpected' => true], $this->bearerHeaders($admin))->assertUnprocessable()->assertJsonValidationErrors(['unexpected']);
});

test('warehouses paginate deterministically and search by name', function (): void {
    $admin = $this->administrator();
    $models = Warehouse::factory()->count(16)->create(['name' => 'Find Me']);
    Warehouse::factory()->create(['name' => 'Other']);
    $this->getJson('/api/v1/warehouses', $this->bearerHeaders($admin))->assertOk()->assertJsonCount(15, 'data')->assertJsonPath('meta.per_page', 15)->assertJsonPath('meta.total', 17);
    $this->getJson('/api/v1/warehouses?search=find%20me&per_page=2&page=2', $this->bearerHeaders($admin))->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('meta.total', 16)->assertJsonPath('data.0.id', $models[2]->id);
    foreach (['per_page=101', 'per_page=0', 'page=0', 'search[]=bad'] as $query) {
        $this->getJson('/api/v1/warehouses?'.$query, $this->bearerHeaders($admin))->assertUnprocessable();
    }
});

test('warehouses return 404 for missing and malformed identifiers', function (): void {
    $admin = $this->administrator();
    foreach (['999999', 'invalid', '999999999999999999999999'] as $id) {
        foreach (['GET', 'PATCH', 'DELETE'] as $method) {
            $this->json($method, '/api/v1/warehouses/'.$id, [], $this->bearerHeaders($admin))->assertNotFound();
        }
    }
});

test('warehouses reject changes to immutable code even when unchanged', function (): void {
    $admin = $this->administrator();
    $model = Warehouse::factory()->create();
    foreach (['CHANGED', $model->code, null, ''] as $value) {
        $this->patchJson('/api/v1/warehouses/'.$model->id, ['code' => $value], $this->bearerHeaders($admin))->assertUnprocessable()->assertJsonValidationErrors(['code']);
    }
    expect($model->fresh()->code)->toBe($model->code);
});

test('warehouses filter active status and validate it', function (): void {
    $admin = $this->administrator();
    Warehouse::factory()->count(2)->create(['is_active' => true]);
    $inactive = Warehouse::factory()->create(['is_active' => false]);
    $this->getJson('/api/v1/warehouses?is_active=0', $this->bearerHeaders($admin))->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $inactive->id);
    $this->getJson('/api/v1/warehouses?is_active=1', $this->bearerHeaders($admin))->assertOk()->assertJsonCount(2, 'data');
    $this->getJson('/api/v1/warehouses?is_active=invalid', $this->bearerHeaders($admin))->assertUnprocessable();
});

test('warehouses enforce database uniqueness', function (): void {
    $model = Warehouse::factory()->create();
    expect(fn () => DB::transaction(fn () => Warehouse::factory()->create(['code' => $model->code])))
        ->toThrow(UniqueConstraintViolationException::class);
});

test('warehouses validate identifiers and active flags', function (): void {
    $admin = $this->administrator();
    $payload = Warehouse::factory()->make()->only(['name', 'code', 'is_active']);
    foreach (['bad code', '', null, str_repeat('A', 65)] as $value) {
        $this->postJson('/api/v1/warehouses', array_replace($payload, ['code' => $value]), $this->bearerHeaders($admin))->assertUnprocessable()->assertJsonValidationErrors(['code']);
    }
    $this->postJson('/api/v1/warehouses', array_replace($payload, ['is_active' => 'invalid']), $this->bearerHeaders($admin))->assertUnprocessable()->assertJsonValidationErrors(['is_active']);
});

test('warehouses allow explicitly delegated write permissions', function (): void {
    $this->administrator();
    $writer = User::factory()->create();
    $writer->givePermissionTo(['warehouses.create', 'warehouses.update', 'warehouses.delete']);
    $payload = ['name' => 'Delegated', 'code' => 'DELEGATED'];
    $response = $this->postJson('/api/v1/warehouses', $payload, $this->bearerHeaders($writer))->assertCreated();
    $id = $response->json('data.id');
    $this->getJson('/api/v1/warehouses/'.$id, $this->bearerHeaders($writer))->assertForbidden();
    $this->patchJson('/api/v1/warehouses/'.$id, ['name' => 'Updated'], $this->bearerHeaders($writer))->assertOk();
    $this->deleteJson('/api/v1/warehouses/'.$id, [], $this->bearerHeaders($writer))->assertNoContent();
});
