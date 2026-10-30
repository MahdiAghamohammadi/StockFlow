<?php

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\StockBalance;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\OrderService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

test('creating an order snapshots catalog values reserves stock and returns exact decimal totals', function (): void {
    $admin = $this->administrator();
    $product = Product::factory()->create(['name' => 'Original Name', 'sku' => 'ORIGINAL', 'price' => '12.35']);
    $warehouse = Warehouse::factory()->create();
    $balance = StockBalance::factory()->create(['product_id' => $product->id, 'warehouse_id' => $warehouse->id, 'quantity' => 10]);

    $response = $this->postJson('/api/v1/orders', ['warehouse_id' => $warehouse->id, 'items' => [['product_id' => $product->id, 'quantity' => 3]]], $this->bearerHeaders($admin))
        ->assertCreated()->assertJsonPath('data.status', 'pending')->assertJsonPath('data.created_by', $admin->id)->assertJsonPath('data.total_amount', '37.05')
        ->assertJsonPath('data.items.0.product_name', 'Original Name')->assertJsonPath('data.items.0.sku', 'ORIGINAL')->assertJsonPath('data.items.0.unit_price', '12.35')
        ->assertJsonPath('data.items.0.line_total', '37.05')->assertJsonPath('data.items.0.quantity', 3);
    expect($balance->fresh()->quantity)->toBe(10);
    expect($balance->fresh()->reserved_quantity)->toBe(3);
    $this->assertDatabaseCount('stock_movements', 0);
    $product->update(['name' => 'New Name', 'price' => '99.99']);
    $this->getJson('/api/v1/orders/'.$response->json('data.id'), $this->bearerHeaders($admin))->assertOk()->assertJsonPath('data.items.0.product_name', 'Original Name')->assertJsonPath('data.items.0.unit_price', '12.35')->assertJsonPath('data.items.0.sku', 'ORIGINAL');
    $this->getJson('/api/v1/inventory/balances', $this->bearerHeaders($admin))->assertOk()->assertJsonPath('data.0.quantity', 10)->assertJsonPath('data.0.reserved_quantity', 3)->assertJsonPath('data.0.available_quantity', 7);
});

test('multiple lines calculate exact totals and lock reversed product input safely', function (): void {
    $admin = $this->administrator();
    $warehouse = Warehouse::factory()->create();
    $first = Product::factory()->create(['price' => '0.10']);
    $second = Product::factory()->create(['price' => '19.99']);
    foreach ([$first, $second] as $product) {
        StockBalance::factory()->create(['product_id' => $product->id, 'warehouse_id' => $warehouse->id]);
    }
    $this->postJson('/api/v1/orders', ['warehouse_id' => $warehouse->id, 'items' => [['product_id' => $second->id, 'quantity' => 2], ['product_id' => $first->id, 'quantity' => 3]]], $this->bearerHeaders($admin))
        ->assertCreated()->assertJsonPath('data.total_amount', '40.28')->assertJsonCount(2, 'data.items')->assertJsonPath('data.items.0.product_id', $first->id)->assertJsonPath('data.items.0.line_total', '0.30')->assertJsonPath('data.items.1.line_total', '39.98');
    expect(StockBalance::orderBy('product_id')->pluck('reserved_quantity')->all())->toBe([3, 2]);
});

test('insufficient available stock rolls back every order line including earlier reservations', function (bool $missingBalance): void {
    $admin = $this->administrator();
    $warehouse = Warehouse::factory()->create();
    $first = StockBalance::factory()->create(['warehouse_id' => $warehouse->id, 'quantity' => 10, 'reserved_quantity' => 2]);
    $second = Product::factory()->create();
    if (! $missingBalance) {
        StockBalance::factory()->create(['product_id' => $second->id, 'warehouse_id' => $warehouse->id, 'quantity' => 10, 'reserved_quantity' => 9]);
    }
    $before = StockBalance::orderBy('id')->get()->toArray();
    $this->postJson('/api/v1/orders', ['warehouse_id' => $warehouse->id, 'items' => [['product_id' => $first->product_id, 'quantity' => 3], ['product_id' => $second->id, 'quantity' => 2]]], $this->bearerHeaders($admin))->assertConflict()->assertJsonPath('message', 'Insufficient stock.');
    expect(StockBalance::orderBy('id')->get()->toArray())->toBe($before);
    $this->assertDatabaseCount('orders', 0);
    $this->assertDatabaseCount('order_items', 0);
    $this->assertDatabaseCount('stock_movements', 0);
})->with([true, false]);

test('confirming preserves reservations and cancellation releases pending or confirmed orders', function (bool $confirm): void {
    $admin = $this->administrator();
    $balance = StockBalance::factory()->create();
    $order = app(OrderService::class)->create($admin, ['warehouse_id' => $balance->warehouse_id, 'items' => [['product_id' => $balance->product_id, 'quantity' => 4]]]);
    if ($confirm) {
        $this->postJson('/api/v1/orders/'.$order->id.'/confirm', [], $this->bearerHeaders($admin))->assertOk()->assertJsonPath('data.status', 'confirmed');
        expect($balance->fresh()->reserved_quantity)->toBe(4);
        expect($balance->fresh()->quantity)->toBe(10);
    }
    // Cancellation must still release stock when the catalog is deactivated.
    $balance->product->update(['is_active' => false]);
    $balance->warehouse->update(['is_active' => false]);
    $this->postJson('/api/v1/orders/'.$order->id.'/cancel', [], $this->bearerHeaders($admin))->assertOk()->assertJsonPath('data.status', 'cancelled');
    expect($balance->fresh()->reserved_quantity)->toBe(0);
    expect($balance->fresh()->quantity)->toBe(10);
    $this->assertDatabaseCount('stock_movements', 0);
})->with([false, true]);

test('fulfillment consumes only this orders reservations and creates linked physical movements', function (): void {
    $admin = $this->administrator();
    $warehouse = Warehouse::factory()->create();
    $first = StockBalance::factory()->create(['warehouse_id' => $warehouse->id, 'quantity' => 10, 'reserved_quantity' => 2]);
    $second = StockBalance::factory()->create(['warehouse_id' => $warehouse->id, 'quantity' => 20]);
    $order = app(OrderService::class)->create($admin, ['warehouse_id' => $warehouse->id, 'items' => [['product_id' => $first->product_id, 'quantity' => 3], ['product_id' => $second->product_id, 'quantity' => 4]]]);
    $this->postJson('/api/v1/orders/'.$order->id.'/confirm', [], $this->bearerHeaders($admin))->assertOk();
    $this->postJson('/api/v1/orders/'.$order->id.'/fulfill', [], $this->bearerHeaders($admin))->assertOk()->assertJsonPath('data.status', 'fulfilled');
    expect($first->fresh()->quantity)->toBe(7);
    expect($first->fresh()->reserved_quantity)->toBe(2);
    expect($second->fresh()->quantity)->toBe(16);
    expect($second->fresh()->reserved_quantity)->toBe(0);
    $this->assertDatabaseCount('stock_movements', 2);
    foreach ([$first->product_id => 3, $second->product_id => 4] as $productId => $quantity) {
        $this->assertDatabaseHas('stock_movements', ['product_id' => $productId, 'warehouse_id' => $warehouse->id, 'order_id' => $order->id, 'type' => 'out', 'quantity' => $quantity, 'created_by' => $admin->id, 'reference_id' => null]);
    }
    expect(StockMovement::firstOrFail()->order->is($order))->toBeTrue();
});

test('invalid and repeated transitions never double-consume or double-release', function (string $terminal): void {
    $admin = $this->administrator();
    $balance = StockBalance::factory()->create();
    $orders = app(OrderService::class);
    $order = $orders->create($admin, ['warehouse_id' => $balance->warehouse_id, 'items' => [['product_id' => $balance->product_id, 'quantity' => 3]]]);
    $this->postJson('/api/v1/orders/'.$order->id.'/fulfill', [], $this->bearerHeaders($admin))->assertConflict();
    expect($order->fresh()->status)->toBe('pending');
    expect($balance->fresh()->reserved_quantity)->toBe(3);
    $orders->confirm($admin, $order);
    $this->postJson('/api/v1/orders/'.$order->id.'/confirm', [], $this->bearerHeaders($admin))->assertConflict();
    $orders->{$terminal}($admin, $order);
    $before = $balance->fresh()->toArray();
    $movements = StockMovement::count();
    foreach (['confirm', 'fulfill', 'cancel'] as $action) {
        $this->postJson('/api/v1/orders/'.$order->id.'/'.$action, [], $this->bearerHeaders($admin))->assertConflict();
    }
    expect($balance->fresh()->toArray())->toBe($before);
    expect(StockMovement::count())->toBe($movements);
})->with(['cancel', 'fulfill']);

test('manual stock-out and transfers cannot consume reserved units and stock-in preserves them', function (string $operation): void {
    $admin = $this->administrator();
    $balance = StockBalance::factory()->create(['quantity' => 10, 'reserved_quantity' => 7]);
    $destination = Warehouse::factory()->create();
    $payload = ['product_id' => $balance->product_id, 'quantity' => 4];
    $payload += $operation === 'transfers' ? ['from_warehouse_id' => $balance->warehouse_id, 'to_warehouse_id' => $destination->id] : ['warehouse_id' => $balance->warehouse_id];
    $this->postJson('/api/v1/inventory/'.$operation, $payload, $this->bearerHeaders($admin))->assertConflict();
    expect($balance->fresh()->quantity)->toBe(10);
    expect($balance->fresh()->reserved_quantity)->toBe(7);
    $this->assertDatabaseCount('stock_movements', 0);
    $this->postJson('/api/v1/inventory/'.$operation, array_replace($payload, ['quantity' => 3]), $this->bearerHeaders($admin))->assertCreated();
    expect($balance->fresh()->quantity)->toBe(7);
    expect($balance->fresh()->reserved_quantity)->toBe(7);
    $this->postJson('/api/v1/inventory/stock-in', ['product_id' => $balance->product_id, 'warehouse_id' => $balance->warehouse_id, 'quantity' => 2], $this->bearerHeaders($admin))->assertCreated();
    expect($balance->fresh()->quantity)->toBe(9);
    expect($balance->fresh()->reserved_quantity)->toBe(7);
})->with(['stock-out', 'transfers']);

test('order endpoints require authentication permissions and an active user', function (string $method, string $suffix): void {
    $admin = $this->administrator();
    $staff = User::factory()->staff()->create();
    $order = Order::factory()->create();
    $uri = '/api/v1/orders'.str_replace('{id}', (string) $order->id, $suffix);
    $this->json($method, $uri)->assertUnauthorized();
    $this->json($method, $uri, [], $this->bearerHeaders($staff))->assertForbidden();
    $admin->forceFill(['is_active' => false])->save();
    $this->json($method, $uri, [], $this->bearerHeaders($admin))->assertUnauthorized();
    $this->assertDatabaseCount('stock_movements', 0);
})->with([['POST', ''], ['GET', ''], ['GET', '/{id}'], ['POST', '/{id}/confirm'], ['POST', '/{id}/fulfill'], ['POST', '/{id}/cancel']]);

test('inactive products and warehouses cannot create orders or fulfill reservations', function (string $inactive): void {
    $admin = $this->administrator();
    $balance = StockBalance::factory()->create();
    $payload = ['warehouse_id' => $balance->warehouse_id, 'items' => [['product_id' => $balance->product_id, 'quantity' => 3]]];
    $order = app(OrderService::class)->create($admin, $payload);
    app(OrderService::class)->confirm($admin, $order);
    $balance->{$inactive}->update(['is_active' => false]);
    $this->postJson('/api/v1/orders', $payload, $this->bearerHeaders($admin))->assertUnprocessable();
    $this->postJson('/api/v1/orders/'.$order->id.'/fulfill', [], $this->bearerHeaders($admin))->assertUnprocessable();
    $this->assertDatabaseCount('orders', 1);
    expect($order->fresh()->status)->toBe('confirmed');
    expect($balance->fresh()->reserved_quantity)->toBe(3);
    expect($balance->fresh()->quantity)->toBe(10);
    $this->assertDatabaseCount('stock_movements', 0);
})->with(['product', 'warehouse']);

test('order quantities require positive whole JSON integers', function (mixed $quantity): void {
    $admin = $this->administrator();
    $balance = StockBalance::factory()->create();
    $this->postJson('/api/v1/orders', ['warehouse_id' => $balance->warehouse_id, 'items' => [['product_id' => $balance->product_id, 'quantity' => $quantity]]], $this->bearerHeaders($admin), JSON_PRESERVE_ZERO_FRACTION)->assertUnprocessable()->assertJsonValidationErrors(['items.0.quantity']);
    expect($balance->fresh()->reserved_quantity)->toBe(0);
    $this->assertDatabaseCount('orders', 0);
})->with(['zero' => [0], 'negative' => [-1], 'fraction' => [1.5], 'float' => [1.0], 'overflow' => [PHP_INT_MAX + 1], 'string' => ['1'], 'exponent' => ['1e2'], 'malformed' => ['1x'], 'boolean' => [true], 'null' => [null], 'array' => [[]]]);

test('order clients cannot control creator status totals prices or snapshots', function (array $extra, array $lineExtra): void {
    $admin = $this->administrator();
    $balance = StockBalance::factory()->create();
    $payload = ['warehouse_id' => $balance->warehouse_id, 'items' => [array_merge(['product_id' => $balance->product_id, 'quantity' => 1], $lineExtra)]];
    $this->postJson('/api/v1/orders', array_merge($payload, $extra), $this->bearerHeaders($admin))->assertUnprocessable();
    expect($balance->fresh()->reserved_quantity)->toBe(0);
    $this->assertDatabaseCount('orders', 0);
})->with([
    [['created_by' => 1], []], [['status' => 'fulfilled'], []], [['total_amount' => '0.00'], []],
    [[], ['unit_price' => '0.01']], [[], ['price' => '0.01']], [[], ['line_total' => '0.01']], [[], ['product_name' => 'Spoof']], [[], ['sku' => 'SPOOF']],
]);

test('orders validate line structure duplicates and identifiers', function (): void {
    $admin = $this->administrator();
    $balance = StockBalance::factory()->create();
    $line = ['product_id' => $balance->product_id, 'quantity' => 1];
    $valid = ['warehouse_id' => $balance->warehouse_id, 'items' => [$line]];
    $invalid = [
        [], ['warehouse_id' => $balance->warehouse_id, 'items' => []],
        array_replace($valid, ['items' => array_fill(0, 51, $line)]),
        array_replace($valid, ['items' => [$line, $line]]),
        array_replace($valid, ['items' => [$line, ['product_id' => (string) $balance->product_id, 'quantity' => 1]]]),
        array_replace($valid, ['items' => ['key' => $line]]),
        array_replace($valid, ['items' => ['invalid']]),
        array_replace($valid, ['items' => [['product_id' => $balance->product_id]]]),
        array_replace($valid, ['items' => [['quantity' => 1]]]),
    ];
    foreach ([0, -1, 999999, 'invalid', '99999999999999999999999', null, 1.5] as $value) {
        $invalid[] = array_replace($valid, ['warehouse_id' => $value]);
        $invalid[] = array_replace($valid, ['items' => [['product_id' => $value, 'quantity' => 1]]]);
    }
    foreach ($invalid as $payload) {
        $this->postJson('/api/v1/orders', $payload, $this->bearerHeaders($admin))->assertUnprocessable();
    }
    $this->assertDatabaseCount('orders', 0);
    $this->assertDatabaseCount('order_items', 0);
    expect($balance->fresh()->reserved_quantity)->toBe(0);
});

test('orders accept up to fifty distinct lines', function (): void {
    $admin = $this->administrator();
    $warehouse = Warehouse::factory()->create();
    $lines = [];
    for ($i = 0; $i < 50; $i++) {
        $balance = StockBalance::factory()->create(['warehouse_id' => $warehouse->id]);
        $lines[] = ['product_id' => $balance->product_id, 'quantity' => 1];
    }
    $this->postJson('/api/v1/orders', ['warehouse_id' => $warehouse->id, 'items' => $lines], $this->bearerHeaders($admin))->assertCreated()->assertJsonCount(50, 'data.items');
    $this->assertDatabaseCount('order_items', 50);
    expect((int) StockBalance::sum('reserved_quantity'))->toBe(50);
});

test('monetary overflow returns 422 and rolls back reservations', function (bool $grandTotal): void {
    $admin = $this->administrator();
    $warehouse = Warehouse::factory()->create();
    $lines = [];
    for ($i = 0; $i < ($grandTotal ? 2 : 1); $i++) {
        $product = Product::factory()->create(['price' => '9999999999999.99']);
        StockBalance::factory()->create(['product_id' => $product->id, 'warehouse_id' => $warehouse->id, 'quantity' => 2000]);
        $lines[] = ['product_id' => $product->id, 'quantity' => $grandTotal ? 1000 : 1001];
    }
    $this->postJson('/api/v1/orders', ['warehouse_id' => $warehouse->id, 'items' => $lines], $this->bearerHeaders($admin))->assertUnprocessable()->assertJsonValidationErrors(['items']);
    expect((int) StockBalance::sum('reserved_quantity'))->toBe(0);
    $this->assertDatabaseCount('orders', 0);
    $this->assertDatabaseCount('order_items', 0);
})->with([false, true]);

test('large exact monetary totals and free items remain decimal strings', function (string $price, int $quantity, string $total): void {
    $admin = $this->administrator();
    $product = Product::factory()->create(['price' => $price]);
    $balance = StockBalance::factory()->create(['product_id' => $product->id, 'quantity' => $quantity]);
    $this->postJson('/api/v1/orders', ['warehouse_id' => $balance->warehouse_id, 'items' => [['product_id' => $product->id, 'quantity' => $quantity]]], $this->bearerHeaders($admin))->assertCreated()->assertJsonPath('data.total_amount', $total)->assertJsonPath('data.items.0.line_total', $total);
})->with([['9999999999999.99', 1000, '9999999999999990.00'], ['0.00', PHP_INT_MAX, '0.00']]);

test('orders paginate in deterministic order and filter status and warehouse', function (): void {
    $admin = $this->administrator();
    $warehouse = Warehouse::factory()->create();
    $orders = Order::factory()->count(16)->create(['warehouse_id' => $warehouse->id, 'status' => 'cancelled']);
    $pending = Order::factory()->create(['warehouse_id' => $warehouse->id]);
    Order::factory()->create(['status' => 'cancelled']);
    $this->getJson('/api/v1/orders', $this->bearerHeaders($admin))->assertOk()->assertJsonCount(15, 'data')->assertJsonPath('meta.total', 18)->assertJsonPath('meta.per_page', 15);
    $this->getJson('/api/v1/orders?per_page=2&page=2', $this->bearerHeaders($admin))->assertOk()->assertJsonPath('data.0.id', $orders[2]->id)->assertJsonPath('meta.current_page', 2);
    $this->getJson('/api/v1/orders?status=cancelled&warehouse_id='.$warehouse->id.'&per_page=100', $this->bearerHeaders($admin))->assertOk()->assertJsonCount(16, 'data');
    $this->getJson('/api/v1/orders?status=pending', $this->bearerHeaders($admin))->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $pending->id);
    $this->getJson('/api/v1/orders?warehouse_id=999999', $this->bearerHeaders($admin))->assertOk()->assertJsonCount(0, 'data');
    foreach (['status=invalid', 'per_page=101', 'per_page=0', 'page=0', 'warehouse_id=invalid', 'warehouse_id=999999999999999999999999', 'unexpected=true'] as $query) {
        $this->getJson('/api/v1/orders?'.$query, $this->bearerHeaders($admin))->assertUnprocessable();
    }
});

test('missing or malformed orders return 404 and order editing is unavailable', function (): void {
    $admin = $this->administrator();
    foreach (['999999', 'invalid', '999999999999999999999999'] as $id) {
        $this->getJson('/api/v1/orders/'.$id, $this->bearerHeaders($admin))->assertNotFound();
        foreach (['confirm', 'fulfill', 'cancel'] as $action) {
            $this->postJson('/api/v1/orders/'.$id.'/'.$action, [], $this->bearerHeaders($admin))->assertNotFound();
        }
    }
    $order = Order::factory()->create();
    $this->patchJson('/api/v1/orders/'.$order->id, ['status' => 'fulfilled'], $this->bearerHeaders($admin))->assertMethodNotAllowed();
    $this->deleteJson('/api/v1/orders/'.$order->id, [], $this->bearerHeaders($admin))->assertMethodNotAllowed();
    $this->postJson('/api/v1/orders/'.$order->id.'/confirm', ['status' => 'fulfilled'], $this->bearerHeaders($admin))->assertUnprocessable()->assertJsonValidationErrors(['status']);
});

test('database constraints protect reserved stock money quantities order status and history', function (): void {
    $admin = $this->administrator();
    $balance = StockBalance::factory()->create(['quantity' => 10]);
    $order = app(OrderService::class)->create($admin, ['warehouse_id' => $balance->warehouse_id, 'items' => [['product_id' => $balance->product_id, 'quantity' => 3]]]);
    $item = $order->items->first();
    foreach ([
        fn () => $balance->update(['reserved_quantity' => -1]),
        fn () => $balance->update(['reserved_quantity' => 11]),
        fn () => $balance->update(['quantity' => 2]),
        fn () => $order->update(['status' => 'unknown']),
        fn () => $order->update(['total_amount' => '-0.01']),
        fn () => $item->update(['quantity' => 0]),
        fn () => $item->update(['unit_price' => '-0.01']),
        fn () => $item->update(['line_total' => '-0.01']),
        fn () => OrderItem::factory()->create(['order_id' => $order->id, 'product_id' => $item->product_id]),
        fn () => $order->delete(),
        fn () => $admin->delete(),
    ] as $write) {
        expect(fn () => DB::transaction($write))->toThrow(QueryException::class);
    }
});

test('order history prevents catalog deletion even after cancellation without inventory rows', function (): void {
    $admin = $this->administrator();
    $order = Order::factory()->create(['status' => 'cancelled']);
    $item = OrderItem::factory()->create(['order_id' => $order->id]);
    $this->deleteJson('/api/v1/products/'.$item->product_id, [], $this->bearerHeaders($admin))->assertConflict();
    $this->deleteJson('/api/v1/warehouses/'.$order->warehouse_id, [], $this->bearerHeaders($admin))->assertConflict();
    $this->assertModelExists($item->product);
    $this->assertModelExists($order->warehouse);
    $this->assertModelExists($order);
});

test('fulfillment failure on a later line rolls back status physical reserved and movement changes', function (): void {
    $admin = $this->administrator();
    $warehouse = Warehouse::factory()->create();
    $balances = StockBalance::factory()->count(2)->create(['warehouse_id' => $warehouse->id]);
    $order = app(OrderService::class)->create($admin, ['warehouse_id' => $warehouse->id, 'items' => $balances->map(fn ($balance) => ['product_id' => $balance->product_id, 'quantity' => 3])->all()]);
    app(OrderService::class)->confirm($admin, $order);
    $before = StockBalance::orderBy('id')->get()->toArray();
    $event = 'eloquent.creating: '.StockMovement::class;
    $attempts = 0;
    Event::listen($event, function () use (&$attempts): void {
        if (++$attempts === 2) {
            throw new RuntimeException('Simulated fulfillment failure.');
        }
    });
    try {
        expect(fn () => app(OrderService::class)->fulfill($admin, $order))->toThrow(RuntimeException::class, 'Simulated fulfillment failure.');
    } finally {
        Event::forget($event);
    }
    expect($attempts)->toBe(2);
    expect($order->fresh()->status)->toBe('confirmed');
    expect(StockBalance::orderBy('id')->get()->toArray())->toBe($before);
    $this->assertDatabaseCount('stock_movements', 0);
});

test('order permissions remain additive web grants and can be delegated independently', function (): void {
    $admin = $this->administrator();
    $custom = Role::create(['name' => 'custom-order-reader', 'guard_name' => 'web']);
    $custom->givePermissionTo('products.view');
    $staff = Role::findByName('staff', 'web');
    $staff->givePermissionTo('categories.view');
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->seed(RolesAndPermissionsSeeder::class);
    foreach (['orders.view', 'orders.create', 'orders.confirm', 'orders.fulfill', 'orders.cancel'] as $permission) {
        expect($admin->fresh()->hasPermissionTo($permission, 'web'))->toBeTrue();
        expect($staff->fresh()->hasPermissionTo($permission, 'web'))->toBeFalse();
        expect($custom->fresh()->hasPermissionTo($permission, 'web'))->toBeFalse();
    }
    expect($staff->fresh()->hasPermissionTo('categories.view'))->toBeTrue();
    expect($custom->fresh()->hasPermissionTo('products.view'))->toBeTrue();
    $creator = User::factory()->create();
    $creator->givePermissionTo('orders.create');
    $balance = StockBalance::factory()->create();
    $response = $this->postJson('/api/v1/orders', ['warehouse_id' => $balance->warehouse_id, 'items' => [['product_id' => $balance->product_id, 'quantity' => 2]]], $this->bearerHeaders($creator))->assertCreated();
    $id = $response->json('data.id');
    $this->getJson('/api/v1/orders/'.$id, $this->bearerHeaders($creator))->assertForbidden();
    foreach (['confirm', 'fulfill', 'cancel'] as $action) {
        $this->postJson('/api/v1/orders/'.$id.'/'.$action, [], $this->bearerHeaders($creator))->assertForbidden();
    }
    $creator->givePermissionTo(['orders.confirm', 'orders.fulfill', 'orders.view']);
    $this->postJson('/api/v1/orders/'.$id.'/confirm', [], $this->bearerHeaders($creator))->assertOk();
    $this->postJson('/api/v1/orders/'.$id.'/fulfill', [], $this->bearerHeaders($creator))->assertOk();
    $this->getJson('/api/v1/orders', $this->bearerHeaders($creator))->assertOk();
    $this->getJson('/api/v1/orders/'.$id, $this->bearerHeaders($creator))->assertOk();
    $canceller = User::factory()->create();
    $canceller->givePermissionTo('orders.cancel');
    $other = app(OrderService::class)->create($admin, ['warehouse_id' => $balance->warehouse_id, 'items' => [['product_id' => $balance->product_id, 'quantity' => 1]]]);
    $this->postJson('/api/v1/orders/'.$other->id.'/cancel', [], $this->bearerHeaders($canceller))->assertOk();
});
