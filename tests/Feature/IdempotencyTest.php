<?php

use App\Http\Requests\StockAdjustmentRequest;
use App\Models\Order;
use App\Models\Product;
use App\Models\StockBalance;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\IdempotencyService;
use App\Services\InventoryService;
use App\Services\OrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;

uses(RefreshDatabase::class);

test('keyed stock-in replays the original successful JSON and movement without repeating stock writes', function (): void {
    $admin = $this->administrator();
    $product = Product::factory()->create();
    $warehouse = Warehouse::factory()->create();
    $payload = ['product_id' => $product->id, 'warehouse_id' => $warehouse->id, 'quantity' => 5];
    $headers = $this->bearerHeaders($admin) + ['Idempotency-Key' => 'retry-stock-in-0001'];
    $first = $this->postJson('/api/v1/inventory/stock-in', $payload, $headers)->assertCreated();
    $product->update(['name' => 'Renamed after first request', 'is_active' => false]);
    app('auth')->forgetGuards();
    $this->postJson('/api/v1/inventory/stock-in', ['quantity' => 5, 'warehouse_id' => (string) $warehouse->id, 'product_id' => (string) $product->id], $headers)->assertCreated()->assertExactJson($first->json());
    expect(StockBalance::firstOrFail()->quantity)->toBe(5);
    $this->assertDatabaseCount('stock_movements', 1);
    $this->assertDatabaseCount('idempotency_records', 1);
    $record = DB::table('idempotency_records')->first();
    expect($record->key)->toBe(hash('sha256', 'retry-stock-in-0001'));
    expect($record->status_code)->toBe(201);
    expect(json_decode($record->response_payload, true)['data']['id'])->toBe($first->json('data.id'));
});

test('keyed stock-out retries do not consume stock a second time', function (): void {
    $admin = $this->administrator();
    $balance = StockBalance::factory()->create(['quantity' => 7]);
    $payload = ['product_id' => $balance->product_id, 'warehouse_id' => $balance->warehouse_id, 'quantity' => 7];
    $first = $this->postJson('/api/v1/inventory/stock-out', $payload, $this->bearerHeaders($admin) + ['Idempotency-Key' => 'retry-stock-out-1'])->assertCreated();
    $this->postJson('/api/v1/inventory/stock-out', $payload, $this->bearerHeaders($admin) + ['Idempotency-Key' => 'retry-stock-out-1'])->assertCreated()->assertExactJson($first->json());
    expect($balance->fresh()->quantity)->toBe(0);
    $this->assertDatabaseCount('stock_movements', 1);
    $this->assertDatabaseCount('idempotency_records', 1);
});

test('keyed transfers replay both linked movements without transferring again', function (): void {
    $admin = $this->administrator();
    $balance = StockBalance::factory()->create(['quantity' => 7]);
    $destination = Warehouse::factory()->create();
    $payload = ['product_id' => $balance->product_id, 'from_warehouse_id' => $balance->warehouse_id, 'to_warehouse_id' => $destination->id, 'quantity' => 7];
    $first = $this->postJson('/api/v1/inventory/transfers', $payload, $this->bearerHeaders($admin) + ['Idempotency-Key' => 'retry-transfer-1'])->assertCreated();
    $this->postJson('/api/v1/inventory/transfers', $payload, $this->bearerHeaders($admin) + ['Idempotency-Key' => 'retry-transfer-1'])->assertCreated()->assertExactJson($first->json());
    expect($balance->fresh()->quantity)->toBe(0);
    $this->assertDatabaseHas('stock_balances', ['product_id' => $balance->product_id, 'warehouse_id' => $destination->id, 'quantity' => 7]);
    $this->assertDatabaseCount('stock_movements', 2);
    $this->assertDatabaseCount('idempotency_records', 1);
});

test('keyed orders return the original response and reserve once despite later order and catalog changes', function (): void {
    $admin = $this->administrator();
    $balance = StockBalance::factory()->create();
    $payload = ['warehouse_id' => $balance->warehouse_id, 'items' => [['product_id' => $balance->product_id, 'quantity' => 7]]];
    $first = $this->postJson('/api/v1/orders', $payload, $this->bearerHeaders($admin) + ['Idempotency-Key' => 'retry-order-001'])->assertCreated();
    app(OrderService::class)->confirm($admin, Order::findOrFail($first->json('data.id')));
    $balance->product->update(['price' => '99.99', 'name' => 'Changed']);
    $retry = ['items' => [['quantity' => 7, 'product_id' => (string) $balance->product_id]], 'warehouse_id' => (string) $balance->warehouse_id];
    $this->postJson('/api/v1/orders', $retry, $this->bearerHeaders($admin) + ['Idempotency-Key' => 'retry-order-001'])->assertCreated()->assertExactJson($first->json())->assertJsonPath('data.status', 'pending');
    expect($balance->fresh()->reserved_quantity)->toBe(7);
    expect($balance->fresh()->quantity)->toBe(10);
    $this->assertDatabaseCount('orders', 1);
    $this->assertDatabaseCount('order_items', 1);
    $this->assertDatabaseCount('stock_movements', 0);
});

test('a key conflicts with a changed validated quantity for every protected endpoint', function (string $path): void {
    $admin = $this->administrator();
    $balance = StockBalance::factory()->create(['quantity' => 20]);
    $destination = Warehouse::factory()->create();
    $payload = match ($path) {
        'orders' => ['warehouse_id' => $balance->warehouse_id, 'items' => [['product_id' => $balance->product_id, 'quantity' => 2]]],
        'inventory/transfers' => ['product_id' => $balance->product_id, 'from_warehouse_id' => $balance->warehouse_id, 'to_warehouse_id' => $destination->id, 'quantity' => 2],
        default => ['product_id' => $balance->product_id, 'warehouse_id' => $balance->warehouse_id, 'quantity' => 2],
    };
    $this->postJson('/api/v1/'.$path, $payload, $this->bearerHeaders($admin) + ['Idempotency-Key' => 'conflicting-key-1'])->assertCreated();
    $before = StockBalance::orderBy('id')->get()->toArray();
    $movementCount = StockMovement::count();
    if ($path === 'orders') {
        $payload['items'][0]['quantity'] = 3;
    } else {
        $payload['quantity'] = 3;
    }
    $this->postJson('/api/v1/'.$path, $payload, $this->bearerHeaders($admin) + ['Idempotency-Key' => 'conflicting-key-1'])->assertConflict()->assertJsonPath('message', 'The idempotency key was already used with a different payload.');
    expect(StockBalance::orderBy('id')->get()->toArray())->toBe($before);
    expect(StockMovement::count())->toBe($movementCount);
    $this->assertDatabaseCount('idempotency_records', 1);
})->with(['inventory/stock-in', 'inventory/stock-out', 'inventory/transfers', 'orders']);

test('identical keys belong to separate authenticated users', function (): void {
    $admin = $this->administrator();
    $other = User::factory()->administrator()->create();
    $product = Product::factory()->create();
    $warehouse = Warehouse::factory()->create();
    $payload = ['product_id' => $product->id, 'warehouse_id' => $warehouse->id, 'quantity' => 2];
    $first = $this->postJson('/api/v1/inventory/stock-in', $payload, $this->bearerHeaders($admin) + ['Idempotency-Key' => 'same-user-key-001'])->assertCreated();
    $second = $this->postJson('/api/v1/inventory/stock-in', $payload, $this->bearerHeaders($other) + ['Idempotency-Key' => 'same-user-key-001'])->assertCreated();
    expect($second->json('data.id'))->not->toBe($first->json('data.id'));
    expect(StockBalance::firstOrFail()->quantity)->toBe(4);
    $this->assertDatabaseCount('idempotency_records', 2);
});

test('the same key on different operations never replays another operation', function (): void {
    $admin = $this->administrator();
    $product = Product::factory()->create();
    $warehouse = Warehouse::factory()->create();
    $destination = Warehouse::factory()->create();
    $payload = ['product_id' => $product->id, 'warehouse_id' => $warehouse->id, 'quantity' => 10];
    $this->postJson('/api/v1/inventory/stock-in', $payload, $this->bearerHeaders($admin) + ['Idempotency-Key' => 'shared-operation-key'])->assertCreated()->assertJsonPath('data.type', 'in');
    $this->postJson('/api/v1/inventory/stock-out', array_replace($payload, ['quantity' => 2]), $this->bearerHeaders($admin) + ['Idempotency-Key' => 'shared-operation-key'])->assertCreated()->assertJsonPath('data.type', 'out');
    $this->postJson('/api/v1/inventory/transfers', ['product_id' => $product->id, 'from_warehouse_id' => $warehouse->id, 'to_warehouse_id' => $destination->id, 'quantity' => 3], $this->bearerHeaders($admin) + ['Idempotency-Key' => 'shared-operation-key'])->assertCreated()->assertJsonPath('data.0.type', 'transfer_out');
    $this->postJson('/api/v1/orders', ['warehouse_id' => $warehouse->id, 'items' => [['product_id' => $product->id, 'quantity' => 1]]], $this->bearerHeaders($admin) + ['Idempotency-Key' => 'shared-operation-key'])->assertCreated()->assertJsonPath('data.status', 'pending');
    $this->assertDatabaseCount('idempotency_records', 4);
    $this->assertDatabaseCount('stock_movements', 4);
    $this->assertDatabaseHas('stock_balances', ['product_id' => $product->id, 'warehouse_id' => $warehouse->id, 'quantity' => 5, 'reserved_quantity' => 1]);
});

test('requests without a key retain repeatable write behavior', function (): void {
    $admin = $this->administrator();
    $product = Product::factory()->create();
    $warehouse = Warehouse::factory()->create();
    for ($i = 0; $i < 2; $i++) {
        $this->postJson('/api/v1/inventory/stock-in', ['product_id' => $product->id, 'warehouse_id' => $warehouse->id, 'quantity' => 2], $this->bearerHeaders($admin))->assertCreated();
    }
    expect(StockBalance::firstOrFail()->quantity)->toBe(4);
    $this->assertDatabaseCount('stock_movements', 2);
    $this->assertDatabaseCount('idempotency_records', 0);
});

test('idempotency keys are bounded safe opaque ASCII identifiers', function (string $key): void {
    $admin = $this->administrator();
    $product = Product::factory()->create();
    $warehouse = Warehouse::factory()->create();
    $this->postJson('/api/v1/inventory/stock-in', ['product_id' => $product->id, 'warehouse_id' => $warehouse->id, 'quantity' => 1], $this->bearerHeaders($admin) + ['Idempotency-Key' => $key])->assertUnprocessable()->assertJsonValidationErrors(['Idempotency-Key']);
    $this->assertDatabaseCount('idempotency_records', 0);
    $this->assertDatabaseCount('stock_balances', 0);
})->with(['empty' => [''], 'short' => ['1234567'], 'long' => [str_repeat('a', 129)], 'space' => ['with spaces'], 'slash' => ['unsafe/key'], 'unicode' => ['nonascii-é']]);

test('minimum and maximum valid key lengths are accepted', function (string $key): void {
    $admin = $this->administrator();
    $balance = StockBalance::factory()->create();
    $this->postJson('/api/v1/inventory/stock-in', ['product_id' => $balance->product_id, 'warehouse_id' => $balance->warehouse_id, 'quantity' => 1], $this->bearerHeaders($admin) + ['Idempotency-Key' => $key])->assertCreated();
    $this->assertDatabaseCount('idempotency_records', 1);
})->with(['aZ0._:-8', str_repeat('x', 128)]);

test('validation failures do not occupy a key and a corrected request can retry', function (): void {
    $admin = $this->administrator();
    $balance = StockBalance::factory()->create();
    $payload = ['product_id' => $balance->product_id, 'warehouse_id' => $balance->warehouse_id, 'quantity' => 0];
    $this->postJson('/api/v1/inventory/stock-in', $payload, $this->bearerHeaders($admin) + ['Idempotency-Key' => 'validate-retry-01'])->assertUnprocessable();
    $this->assertDatabaseCount('idempotency_records', 0);
    $this->postJson('/api/v1/inventory/stock-in', array_replace($payload, ['quantity' => 1]), $this->bearerHeaders($admin) + ['Idempotency-Key' => 'validate-retry-01'])->assertCreated();
    expect($balance->fresh()->quantity)->toBe(11);
});

test('unauthorized first requests are not cached and can succeed after a grant', function (): void {
    $this->administrator();
    $actor = User::factory()->create();
    $balance = StockBalance::factory()->create();
    $payload = ['product_id' => $balance->product_id, 'warehouse_id' => $balance->warehouse_id, 'quantity' => 1];
    $this->postJson('/api/v1/inventory/stock-in', $payload, $this->bearerHeaders($actor) + ['Idempotency-Key' => 'permission-retry-1'])->assertForbidden();
    $this->assertDatabaseCount('idempotency_records', 0);
    $actor->givePermissionTo('inventory.stock_in');
    $this->postJson('/api/v1/inventory/stock-in', $payload, $this->bearerHeaders($actor) + ['Idempotency-Key' => 'permission-retry-1'])->assertCreated();
    expect($balance->fresh()->quantity)->toBe(11);
});

test('protected replays reject unauthenticated inactive and revoked actors', function (string $denial): void {
    $this->administrator();
    $actor = User::factory()->create();
    $actor->givePermissionTo('inventory.stock_in');
    $balance = StockBalance::factory()->create();
    $payload = ['product_id' => $balance->product_id, 'warehouse_id' => $balance->warehouse_id, 'quantity' => 1];
    $this->postJson('/api/v1/inventory/stock-in', $payload, $this->bearerHeaders($actor) + ['Idempotency-Key' => 'protected-replay-1'])->assertCreated();
    if ($denial === 'inactive') {
        $actor->forceFill(['is_active' => false])->save();
    } elseif ($denial === 'revoked') {
        $actor->revokePermissionTo('inventory.stock_in');
    }
    $headers = $denial === 'unauthenticated' ? [] : $this->bearerHeaders($actor);
    app('auth')->forgetGuards();
    $response = $this->postJson('/api/v1/inventory/stock-in', $payload, $headers + ['Idempotency-Key' => 'protected-replay-1']);
    $response->assertStatus($denial === 'revoked' ? 403 : 401)->assertJsonMissingPath('data');
    expect($balance->fresh()->quantity)->toBe(11);
    $this->assertDatabaseCount('idempotency_records', 1);
})->with(['unauthenticated', 'inactive', 'revoked']);

test('business failures roll back the key so a later retry may succeed', function (): void {
    $admin = $this->administrator();
    $balance = StockBalance::factory()->create(['quantity' => 0]);
    $payload = ['product_id' => $balance->product_id, 'warehouse_id' => $balance->warehouse_id, 'quantity' => 3];
    $this->postJson('/api/v1/inventory/stock-out', $payload, $this->bearerHeaders($admin) + ['Idempotency-Key' => 'failed-business-1'])->assertConflict();
    $this->assertDatabaseCount('idempotency_records', 0);
    $this->assertDatabaseCount('stock_movements', 0);
    $this->postJson('/api/v1/inventory/stock-in', $payload, $this->bearerHeaders($admin))->assertCreated();
    $this->postJson('/api/v1/inventory/stock-out', $payload, $this->bearerHeaders($admin) + ['Idempotency-Key' => 'failed-business-1'])->assertCreated();
    $this->postJson('/api/v1/inventory/stock-out', $payload, $this->bearerHeaders($admin) + ['Idempotency-Key' => 'failed-business-1'])->assertCreated();
    expect($balance->fresh()->quantity)->toBe(0);
    $this->assertDatabaseCount('stock_movements', 2);
    $this->assertDatabaseCount('idempotency_records', 1);
});

test('failure after balance writes leaves neither stock effects nor an idempotency result', function (): void {
    $admin = $this->administrator();
    $balance = StockBalance::factory()->create();
    $event = 'eloquent.created: '.StockMovement::class;
    Event::listen($event, function (): void {
        throw new RuntimeException('Simulated write failure.');
    });
    $payload = ['product_id' => $balance->product_id, 'warehouse_id' => $balance->warehouse_id, 'quantity' => 2];
    try {
        $this->postJson('/api/v1/inventory/stock-in', $payload, $this->bearerHeaders($admin) + ['Idempotency-Key' => 'failed-write-001'])->assertInternalServerError();
    } finally {
        Event::forget($event);
    }
    expect($balance->fresh()->quantity)->toBe(10);
    $this->assertDatabaseCount('stock_movements', 0);
    $this->assertDatabaseCount('idempotency_records', 0);
    $this->postJson('/api/v1/inventory/stock-in', $payload, $this->bearerHeaders($admin) + ['Idempotency-Key' => 'failed-write-001'])->assertCreated();
    expect($balance->fresh()->quantity)->toBe(12);
});

test('order transition retries keep their existing terminal status conflicts', function (): void {
    $admin = $this->administrator();
    $balance = StockBalance::factory()->create();
    $order = app(OrderService::class)->create($admin, ['warehouse_id' => $balance->warehouse_id, 'items' => [['product_id' => $balance->product_id, 'quantity' => 1]]]);
    $this->postJson('/api/v1/orders/'.$order->id.'/cancel', [], $this->bearerHeaders($admin) + ['Idempotency-Key' => 'transition-ignored'])->assertOk();
    $this->postJson('/api/v1/orders/'.$order->id.'/cancel', [], $this->bearerHeaders($admin) + ['Idempotency-Key' => 'transition-ignored'])->assertConflict();
    expect($balance->fresh()->reserved_quantity)->toBe(0);
    $this->assertDatabaseCount('idempotency_records', 0);
});

test('repeated Idempotency-Key headers are rejected without stock writes', function (): void {
    $admin = $this->administrator();
    $balance = StockBalance::factory()->create();
    $this->postJson('/api/v1/inventory/stock-in', ['product_id' => $balance->product_id, 'warehouse_id' => $balance->warehouse_id, 'quantity' => 1], $this->bearerHeaders($admin) + ['Idempotency-Key' => ['first-key-001', 'second-key-001']])->assertUnprocessable()->assertJsonValidationErrors(['Idempotency-Key']);
    $this->assertDatabaseCount('idempotency_records', 0);
    expect($balance->fresh()->quantity)->toBe(10);
});

test('response serialization failure rolls back both completed business writes and the key claim', function (): void {
    $admin = $this->administrator()->fresh();
    $balance = StockBalance::factory()->create();
    $payload = ['product_id' => $balance->product_id, 'warehouse_id' => $balance->warehouse_id, 'quantity' => 2];
    $request = StockAdjustmentRequest::create('/api/v1/inventory/stock-in', 'POST', $payload);
    $request->setContainer(app())->setRedirector(app('redirect'));
    $request->setUserResolver(fn () => $admin);
    $request->setRouteResolver(fn () => Route::getRoutes()->getByName('api.v1.inventory.stock-in'));
    $request->headers->set('Idempotency-Key', 'serialization-failure');
    $request->validateResolved();
    expect(fn () => app(IdempotencyService::class)->execute($request, function () use ($admin, $balance): JsonResponse {
        app(InventoryService::class)->stockIn($admin, $balance->product_id, $balance->warehouse_id, 2);

        return new JsonResponse(['data' => NAN], 201);
    }))->toThrow(InvalidArgumentException::class);
    expect($balance->fresh()->quantity)->toBe(10);
    $this->assertDatabaseCount('stock_movements', 0);
    $this->assertDatabaseCount('idempotency_records', 0);
});
