<?php

use App\Models\Product;
use App\Models\StockBalance;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\InventoryService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

test('stock-in creates a missing balance and records the actor then increases it', function (): void {
    $admin = $this->administrator();
    $product = Product::factory()->create();
    $warehouse = Warehouse::factory()->create();
    $payload = ['product_id' => $product->id, 'warehouse_id' => $warehouse->id, 'quantity' => 7];

    $this->postJson('/api/v1/inventory/stock-in', $payload, $this->bearerHeaders($admin))->assertCreated()
        ->assertJsonPath('data.quantity', 7)->assertJsonPath('data.type', 'in')
        ->assertJsonPath('data.reference_id', null)->assertJsonPath('data.created_by', $admin->id)
        ->assertJsonPath('data.product.id', $product->id)->assertJsonPath('data.warehouse.id', $warehouse->id);
    $this->postJson('/api/v1/inventory/stock-in', $payload, $this->bearerHeaders($admin))->assertCreated();

    $this->assertDatabaseCount('stock_balances', 1);
    $this->assertDatabaseHas('stock_balances', ['product_id' => $product->id, 'warehouse_id' => $warehouse->id, 'quantity' => 14]);
    $this->assertDatabaseCount('stock_movements', 2);
    expect(StockMovement::firstOrFail()->creator->is($admin))->toBeTrue();
});

test('stock-out subtracts stock and retains history when the balance reaches zero', function (): void {
    $admin = $this->administrator();
    $balance = StockBalance::factory()->create(['quantity' => 7]);
    $payload = ['product_id' => $balance->product_id, 'warehouse_id' => $balance->warehouse_id, 'quantity' => 7];

    $this->postJson('/api/v1/inventory/stock-out', $payload, $this->bearerHeaders($admin))->assertCreated()
        ->assertJsonPath('data.type', 'out')->assertJsonPath('data.quantity', 7);

    expect($balance->fresh()->quantity)->toBe(0);
    $this->assertDatabaseHas('stock_movements', $payload + ['type' => 'out', 'created_by' => $admin->id]);
});

test('insufficient stock-out returns 409 without changing balances or history', function (bool $hasBalance): void {
    $admin = $this->administrator();
    $product = Product::factory()->create();
    $warehouse = Warehouse::factory()->create();
    if ($hasBalance) {
        StockBalance::factory()->create(['product_id' => $product->id, 'warehouse_id' => $warehouse->id, 'quantity' => 2]);
    }
    $before = StockBalance::all()->toArray();

    $this->postJson('/api/v1/inventory/stock-out', ['product_id' => $product->id, 'warehouse_id' => $warehouse->id, 'quantity' => 3], $this->bearerHeaders($admin))
        ->assertConflict()->assertJsonPath('message', 'Insufficient stock.');

    expect(StockBalance::all()->toArray())->toBe($before);
    $this->assertDatabaseCount('stock_movements', 0);
})->with([true, false]);

test('transfer updates both balances and writes linked immutable movement history', function (bool $existingDestination): void {
    $admin = $this->administrator();
    $source = StockBalance::factory()->create(['quantity' => 10]);
    $destination = Warehouse::factory()->create();
    if ($existingDestination) {
        StockBalance::factory()->create(['product_id' => $source->product_id, 'warehouse_id' => $destination->id, 'quantity' => 2]);
    }
    $payload = ['product_id' => $source->product_id, 'from_warehouse_id' => $source->warehouse_id, 'to_warehouse_id' => $destination->id, 'quantity' => 4];

    $response = $this->postJson('/api/v1/inventory/transfers', $payload, $this->bearerHeaders($admin))->assertCreated()->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.type', 'transfer_out')->assertJsonPath('data.1.type', 'transfer_in')
        ->assertJsonPath('data.0.warehouse_id', $source->warehouse_id)->assertJsonPath('data.1.warehouse_id', $destination->id);
    $reference = $response->json('data.0.reference_id');
    expect($reference)->toBeUuid();
    $response->assertJsonPath('data.1.reference_id', $reference);
    expect($source->fresh()->quantity)->toBe(6);
    $this->assertDatabaseHas('stock_balances', ['product_id' => $source->product_id, 'warehouse_id' => $destination->id, 'quantity' => $existingDestination ? 6 : 4]);
    $this->assertDatabaseCount('stock_movements', 2);
    expect(StockMovement::where('reference_id', $reference)->where('quantity', 4)->where('created_by', $admin->id)->count())->toBe(2);
})->with([true, false]);

test('insufficient transfer returns 409 without creating destination balance or movements', function (bool $hasSource): void {
    $admin = $this->administrator();
    $product = Product::factory()->create();
    $from = Warehouse::factory()->create();
    $to = Warehouse::factory()->create();
    if ($hasSource) {
        StockBalance::factory()->create(['product_id' => $product->id, 'warehouse_id' => $from->id, 'quantity' => 2]);
    }
    $before = StockBalance::all()->toArray();

    $this->postJson('/api/v1/inventory/transfers', ['product_id' => $product->id, 'from_warehouse_id' => $from->id, 'to_warehouse_id' => $to->id, 'quantity' => 3], $this->bearerHeaders($admin))->assertConflict();

    expect(StockBalance::all()->toArray())->toBe($before);
    $this->assertDatabaseCount('stock_movements', 0);
})->with([true, false]);

test('transfer to the same warehouse returns 422', function (): void {
    $admin = $this->administrator();
    $balance = StockBalance::factory()->create();
    $this->postJson('/api/v1/inventory/transfers', ['product_id' => $balance->product_id, 'from_warehouse_id' => $balance->warehouse_id, 'to_warehouse_id' => $balance->warehouse_id, 'quantity' => 1], $this->bearerHeaders($admin))->assertUnprocessable()->assertJsonValidationErrors(['to_warehouse_id']);
    expect($balance->fresh()->quantity)->toBe(10);
    $this->assertDatabaseCount('stock_movements', 0);
});

test('inventory endpoints require authentication permissions and an active user', function (string $method, string $path): void {
    $admin = $this->administrator();
    $staff = User::factory()->staff()->create();
    $uri = '/api/v1/inventory/'.$path;
    $this->json($method, $uri)->assertUnauthorized();
    $this->json($method, $uri, [], $this->bearerHeaders($staff))->assertForbidden();
    $admin->forceFill(['is_active' => false])->save();
    $this->json($method, $uri, [], $this->bearerHeaders($admin))->assertUnauthorized();
    $this->assertDatabaseCount('stock_balances', 0);
    $this->assertDatabaseCount('stock_movements', 0);
})->with([['POST', 'stock-in'], ['POST', 'stock-out'], ['POST', 'transfers'], ['GET', 'balances'], ['GET', 'movements']]);

test('movement operations reject inactive participants after locking', function (string $operation, string $inactive): void {
    $admin = $this->administrator();
    $product = Product::factory()->create(['is_active' => $inactive !== 'product']);
    $from = Warehouse::factory()->create(['is_active' => $inactive !== 'source']);
    $to = Warehouse::factory()->create(['is_active' => $inactive !== 'destination']);
    $balance = StockBalance::factory()->create(['product_id' => $product->id, 'warehouse_id' => $from->id]);
    $payload = ['product_id' => $product->id, 'quantity' => 1];
    $payload += $operation === 'transfers' ? ['from_warehouse_id' => $from->id, 'to_warehouse_id' => $to->id] : ['warehouse_id' => $from->id];
    $this->postJson('/api/v1/inventory/'.$operation, $payload, $this->bearerHeaders($admin))->assertUnprocessable();
    expect($balance->fresh()->quantity)->toBe(10);
    $this->assertDatabaseCount('stock_balances', 1);
    $this->assertDatabaseCount('stock_movements', 0);
})->with([['stock-in', 'product'], ['stock-in', 'source'], ['stock-out', 'product'], ['stock-out', 'source'], ['transfers', 'product'], ['transfers', 'source'], ['transfers', 'destination']]);

test('invalid whole-unit quantities return 422 for every write', function (mixed $quantity): void {
    $admin = $this->administrator();
    $product = Product::factory()->create();
    $from = Warehouse::factory()->create();
    $to = Warehouse::factory()->create();
    foreach (['stock-in', 'stock-out', 'transfers'] as $operation) {
        $payload = ['product_id' => $product->id, 'quantity' => $quantity];
        $payload += $operation === 'transfers' ? ['from_warehouse_id' => $from->id, 'to_warehouse_id' => $to->id] : ['warehouse_id' => $from->id];
        $this->postJson('/api/v1/inventory/'.$operation, $payload, $this->bearerHeaders($admin), JSON_PRESERVE_ZERO_FRACTION)->assertUnprocessable()->assertJsonValidationErrors(['quantity']);
    }
    $this->assertDatabaseCount('stock_balances', 0);
    $this->assertDatabaseCount('stock_movements', 0);
})->with(['zero' => [0], 'negative' => [-1], 'fraction' => [1.5], 'integral float' => [1.0], 'overflow' => [PHP_INT_MAX + 1], 'numeric string' => ['1'], 'exponent' => ['1e3'], 'malformed' => ['2x'], 'boolean' => [true], 'null' => [null], 'array' => [[]]]);

test('invalid or absent inventory IDs return 422', function (mixed $value): void {
    $admin = $this->administrator();
    foreach (['stock-in', 'stock-out', 'transfers'] as $operation) {
        $payload = ['product_id' => $value, 'quantity' => 1];
        $ids = $operation === 'transfers' ? ['from_warehouse_id', 'to_warehouse_id'] : ['warehouse_id'];
        foreach ($ids as $field) {
            $payload[$field] = $value;
        }
        $this->postJson('/api/v1/inventory/'.$operation, $payload, $this->bearerHeaders($admin))->assertUnprocessable()->assertJsonValidationErrors(array_merge(['product_id'], $ids));
    }
    $this->assertDatabaseCount('stock_movements', 0);
})->with([0, -1, 999999, 'invalid', '99999999999999999999999', null]);

test('inventory rejects missing and server-controlled write fields', function (): void {
    $admin = $this->administrator();
    $this->postJson('/api/v1/inventory/stock-in', [], $this->bearerHeaders($admin))->assertUnprocessable()->assertJsonValidationErrors(['product_id', 'warehouse_id', 'quantity']);
    $product = Product::factory()->create();
    $warehouse = Warehouse::factory()->create();
    $this->postJson('/api/v1/inventory/stock-in', ['product_id' => $product->id, 'warehouse_id' => $warehouse->id, 'quantity' => 1, 'created_by' => $admin->id, 'type' => 'out', 'reference_id' => fake()->uuid()], $this->bearerHeaders($admin))
        ->assertUnprocessable()->assertJsonValidationErrors(['created_by', 'type', 'reference_id']);
    $this->assertDatabaseCount('stock_balances', 0);
    $this->assertDatabaseCount('stock_movements', 0);
});

test('inventory supports BIGINT boundaries and rejects balance overflow atomically', function (): void {
    $admin = $this->administrator();
    $product = Product::factory()->create();
    $warehouse = Warehouse::factory()->create();
    $payload = ['product_id' => $product->id, 'warehouse_id' => $warehouse->id, 'quantity' => PHP_INT_MAX];
    $this->postJson('/api/v1/inventory/stock-in', $payload, $this->bearerHeaders($admin))->assertCreated()->assertJsonPath('data.quantity', PHP_INT_MAX);
    $this->postJson('/api/v1/inventory/stock-in', array_replace($payload, ['quantity' => 1]), $this->bearerHeaders($admin))->assertConflict();
    expect(StockBalance::firstOrFail()->quantity)->toBe(PHP_INT_MAX);
    $this->assertDatabaseCount('stock_movements', 1);
    $this->postJson('/api/v1/inventory/stock-out', $payload, $this->bearerHeaders($admin))->assertCreated();
    expect(StockBalance::firstOrFail()->quantity)->toBe(0);
});

test('overflow at the transfer destination leaves the source and history unchanged', function (): void {
    $admin = $this->administrator();
    $source = StockBalance::factory()->create(['quantity' => 5]);
    $destination = StockBalance::factory()->create(['product_id' => $source->product_id, 'quantity' => PHP_INT_MAX]);
    $this->postJson('/api/v1/inventory/transfers', ['product_id' => $source->product_id, 'from_warehouse_id' => $source->warehouse_id, 'to_warehouse_id' => $destination->warehouse_id, 'quantity' => 1], $this->bearerHeaders($admin))->assertConflict();
    expect($source->fresh()->quantity)->toBe(5);
    expect($destination->fresh()->quantity)->toBe(PHP_INT_MAX);
    $this->assertDatabaseCount('stock_movements', 0);
});

test('an error writing the second transfer movement rolls back both balances and both history rows', function (): void {
    $admin = $this->administrator();
    $source = StockBalance::factory()->create(['quantity' => 5]);
    $destination = Warehouse::factory()->create();
    $attempts = 0;
    $event = 'eloquent.creating: '.StockMovement::class;
    Event::listen($event, function () use (&$attempts): void {
        if (++$attempts === 2) {
            throw new RuntimeException('Simulated second movement failure.');
        }
    });
    try {
        expect(fn () => app(InventoryService::class)->transfer($admin, $source->product_id, $source->warehouse_id, $destination->id, 2))->toThrow(RuntimeException::class, 'Simulated second movement failure.');
    } finally {
        Event::forget($event);
    }
    expect($attempts)->toBe(2);
    expect($source->fresh()->quantity)->toBe(5);
    $this->assertDatabaseCount('stock_balances', 1);
    $this->assertDatabaseCount('stock_movements', 0);
});

test('inventory lists paginate deterministically and filter stock including inactive entities', function (): void {
    $admin = $this->administrator();
    $balance = StockBalance::factory()->create();
    $otherBalances = StockBalance::factory()->count(15)->create();
    StockMovement::factory()->create(['product_id' => $balance->product_id, 'warehouse_id' => $balance->warehouse_id, 'type' => 'in', 'created_by' => $admin->id]);
    StockMovement::factory()->create(['product_id' => $balance->product_id, 'warehouse_id' => $balance->warehouse_id, 'type' => 'out', 'created_by' => $admin->id]);
    $otherMovements = StockMovement::factory()->count(14)->create();
    $balance->product->update(['is_active' => false]);
    $balance->warehouse->update(['is_active' => false]);
    foreach (['balances', 'movements'] as $path) {
        $uri = '/api/v1/inventory/'.$path;
        $this->getJson($uri, $this->bearerHeaders($admin))->assertOk()->assertJsonCount(15, 'data')->assertJsonPath('meta.total', 16)->assertJsonPath('meta.per_page', 15);
        $this->getJson($uri.'?per_page=2&page=2', $this->bearerHeaders($admin))->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('meta.current_page', 2)->assertJsonPath('data.0.id', $path === 'balances' ? $otherBalances[1]->id : $otherMovements[0]->id);
        $response = $this->getJson($uri.'?product_id='.$balance->product_id.'&warehouse_id='.$balance->warehouse_id, $this->bearerHeaders($admin))->assertOk();
        $response->assertJsonCount($path === 'balances' ? 1 : 2, 'data')->assertJsonPath('data.0.product.is_active', false)->assertJsonPath('data.0.warehouse.is_active', false);
        $this->getJson($uri.'?product_id=999999', $this->bearerHeaders($admin))->assertOk()->assertJsonCount(0, 'data');
        foreach (['per_page=101', 'per_page=0', 'page=0', 'product_id=bad', 'warehouse_id=99999999999999999999999', 'unexpected=1'] as $query) {
            $this->getJson($uri.'?'.$query, $this->bearerHeaders($admin))->assertUnprocessable();
        }
    }
    $this->getJson('/api/v1/inventory/movements?type=out', $this->bearerHeaders($admin))->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.type', 'out');
    $this->getJson('/api/v1/inventory/movements?type=invalid', $this->bearerHeaders($admin))->assertUnprocessable();
});

test('inventory history and zero balances prevent catalog deletion', function (string $reference): void {
    $admin = $this->administrator();
    $product = Product::factory()->create();
    $warehouse = Warehouse::factory()->create();
    if ($reference === 'balance') {
        StockBalance::factory()->create(['product_id' => $product->id, 'warehouse_id' => $warehouse->id, 'quantity' => 0]);
    } else {
        StockMovement::factory()->create(['product_id' => $product->id, 'warehouse_id' => $warehouse->id, 'created_by' => $admin->id]);
    }
    $this->deleteJson('/api/v1/products/'.$product->id, [], $this->bearerHeaders($admin))->assertConflict();
    $this->deleteJson('/api/v1/warehouses/'.$warehouse->id, [], $this->bearerHeaders($admin))->assertConflict();
    $this->assertDatabaseHas('products', ['id' => $product->id]);
    $this->assertDatabaseHas('warehouses', ['id' => $warehouse->id]);
    $this->assertDatabaseCount($reference === 'balance' ? 'stock_balances' : 'stock_movements', 1);
})->with(['balance', 'movement']);

test('movement and balance history have no public mutation endpoints', function (): void {
    $admin = $this->administrator();
    $movement = StockMovement::factory()->create(['created_by' => $admin->id]);
    foreach (['PATCH', 'DELETE'] as $method) {
        $this->json($method, '/api/v1/inventory/movements/'.$movement->id, ['quantity' => 99], $this->bearerHeaders($admin))->assertNotFound();
    }
    $this->postJson('/api/v1/inventory/balances', [], $this->bearerHeaders($admin))->assertMethodNotAllowed();
    expect($movement->fresh()->quantity)->toBe(10);
});

test('inventory permissions are additive admin-only web permissions and individually enforced', function (): void {
    $admin = $this->administrator();
    $custom = Role::create(['name' => 'custom-inventory', 'guard_name' => 'web']);
    $custom->givePermissionTo('products.view');
    $staff = Role::findByName('staff', 'web');
    $staff->givePermissionTo('categories.view');
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->seed(RolesAndPermissionsSeeder::class);
    foreach (['inventory.view', 'inventory.stock_in', 'inventory.stock_out', 'inventory.transfer'] as $permission) {
        expect($admin->fresh()->hasPermissionTo($permission, 'web'))->toBeTrue();
        expect($staff->fresh()->hasPermissionTo($permission, 'web'))->toBeFalse();
        expect($custom->fresh()->hasPermissionTo($permission, 'web'))->toBeFalse();
    }
    expect($staff->fresh()->hasPermissionTo('categories.view'))->toBeTrue();
    expect($custom->fresh()->hasPermissionTo('products.view'))->toBeTrue();
    expect(Permission::where('guard_name', '!=', 'web')->exists())->toBeFalse();
    $writer = User::factory()->create();
    $writer->givePermissionTo('inventory.stock_in');
    $product = Product::factory()->create();
    $warehouse = Warehouse::factory()->create();
    $payload = ['product_id' => $product->id, 'warehouse_id' => $warehouse->id, 'quantity' => 2];
    $this->postJson('/api/v1/inventory/stock-in', $payload, $this->bearerHeaders($writer))->assertCreated();
    $this->postJson('/api/v1/inventory/stock-out', $payload, $this->bearerHeaders($writer))->assertForbidden();
    $this->getJson('/api/v1/inventory/balances', $this->bearerHeaders($writer))->assertForbidden();
    $writer->givePermissionTo('inventory.stock_out');
    $this->postJson('/api/v1/inventory/stock-out', $payload, $this->bearerHeaders($writer))->assertCreated();
    $reader = User::factory()->create();
    $reader->givePermissionTo('inventory.view');
    $this->getJson('/api/v1/inventory/balances', $this->bearerHeaders($reader))->assertOk();
    $this->getJson('/api/v1/inventory/movements', $this->bearerHeaders($reader))->assertOk();
});

test('database constraints enforce valid stock quantities uniqueness and audit foreign keys', function (): void {
    $balance = StockBalance::factory()->create();
    $movement = StockMovement::factory()->create();
    $invalidWrites = [
        fn () => $balance->update(['quantity' => -1]),
        fn () => StockBalance::factory()->create(['product_id' => $balance->product_id, 'warehouse_id' => $balance->warehouse_id]),
        fn () => $movement->update(['quantity' => 0]),
        fn () => $movement->update(['type' => 'invalid']),
        fn () => $movement->creator->delete(),
        fn () => $movement->product->delete(),
        fn () => $movement->warehouse->delete(),
    ];
    foreach ($invalidWrites as $write) {
        expect(fn () => DB::transaction($write))->toThrow(QueryException::class);
    }
});

test('product and warehouse filters work independently and combine with movement type', function (): void {
    $admin = $this->administrator();
    $product = Product::factory()->create();
    $warehouse = Warehouse::factory()->create();
    $pairs = [
        ['product_id' => $product->id, 'warehouse_id' => $warehouse->id],
        ['product_id' => $product->id, 'warehouse_id' => Warehouse::factory()->create()->id],
        ['product_id' => Product::factory()->create()->id, 'warehouse_id' => $warehouse->id],
    ];
    foreach ($pairs as $pair) {
        StockBalance::factory()->create($pair);
        StockMovement::factory()->create($pair + ['created_by' => $admin->id, 'type' => 'in']);
    }
    StockMovement::factory()->create($pairs[0] + ['created_by' => $admin->id, 'type' => 'out']);
    foreach (['balances', 'movements'] as $path) {
        $count = $path === 'balances' ? 2 : 3;
        $this->getJson('/api/v1/inventory/'.$path.'?product_id='.$product->id, $this->bearerHeaders($admin))->assertOk()->assertJsonCount($count, 'data');
        $this->getJson('/api/v1/inventory/'.$path.'?warehouse_id='.$warehouse->id, $this->bearerHeaders($admin))->assertOk()->assertJsonCount($count, 'data');
    }
    $this->getJson('/api/v1/inventory/movements?product_id='.$product->id.'&warehouse_id='.$warehouse->id.'&type=out', $this->bearerHeaders($admin))->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.type', 'out');
});

test('a delegated transfer permission allows transfers without granting other inventory actions', function (): void {
    $this->administrator();
    $writer = User::factory()->create();
    $writer->givePermissionTo('inventory.transfer');
    $source = StockBalance::factory()->create();
    $destination = Warehouse::factory()->create();
    $this->postJson('/api/v1/inventory/transfers', ['product_id' => $source->product_id, 'from_warehouse_id' => $source->warehouse_id, 'to_warehouse_id' => $destination->id, 'quantity' => 3], $this->bearerHeaders($writer))->assertCreated();
    expect($source->fresh()->quantity)->toBe(7);
    $this->assertDatabaseHas('stock_balances', ['product_id' => $source->product_id, 'warehouse_id' => $destination->id, 'quantity' => 3]);
    $this->getJson('/api/v1/inventory/movements', $this->bearerHeaders($writer))->assertForbidden();
    $this->postJson('/api/v1/inventory/stock-in', ['product_id' => $source->product_id, 'warehouse_id' => $source->warehouse_id, 'quantity' => 1], $this->bearerHeaders($writer))->assertForbidden();
});
