<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

test('an administrator stocks reserves fulfills and transfers through authenticated HTTP with safe retries', function (): void {
    $admin = $this->administrator();
    $requestIds = [];
    // Use real Sanctum bearer tokens and reset guards through the existing helper
    // for every request, including requests made as the unprivileged actor.
    $api = function (string $method, string $path, array $data = [], ?string $key = null, ?User $actor = null) use ($admin, &$requestIds): TestResponse {
        $headers = $this->bearerHeaders($actor ?? $admin);
        if ($key !== null) {
            $headers['Idempotency-Key'] = $key;
        }
        $response = $this->json($method, '/api/v1/'.$path, $data, $headers)->assertHeader('X-Request-ID');
        $requestId = $response->headers->get('X-Request-ID');
        expect($requestId)->toBeUuid();
        $requestIds[] = $requestId;

        return $response;
    };

    $category = $api('POST', 'categories', ['name' => 'Workshop tools'])->assertCreated();
    $categoryId = $category->json('data.id');
    $product = $api('POST', 'products', [
        'category_id' => $categoryId, 'name' => 'Steel hammer', 'sku' => 'hammer-001', 'price' => '19.99',
    ])->assertCreated()->assertJsonPath('data.category.id', $categoryId)->assertJsonPath('data.price', '19.99');
    $productId = $product->json('data.id');
    $source = $api('POST', 'warehouses', ['name' => 'Main warehouse', 'code' => 'MAIN'])->assertCreated();
    $destination = $api('POST', 'warehouses', ['name' => 'Secondary warehouse', 'code' => 'SECONDARY'])->assertCreated();
    $sourceId = $source->json('data.id');
    $destinationId = $destination->json('data.id');

    $assertBalance = function (int $warehouseId, int $physical, int $reserved, int $available) use ($api, $productId): void {
        $api('GET', 'inventory/balances?product_id='.$productId.'&warehouse_id='.$warehouseId)
            ->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.product_id', $productId)->assertJsonPath('data.0.warehouse_id', $warehouseId)
            ->assertJsonPath('data.0.quantity', $physical)->assertJsonPath('data.0.reserved_quantity', $reserved)
            ->assertJsonPath('data.0.available_quantity', $available);
    };

    // Receive 20 units; a retry must return the original movement, not add 20.
    $stockInput = ['product_id' => $productId, 'warehouse_id' => $sourceId, 'quantity' => 20];
    $stock = $api('POST', 'inventory/stock-in', $stockInput, 'workflow-stock-in-01')->assertCreated()
        ->assertJsonPath('data.type', 'in')->assertJsonPath('data.quantity', 20)->assertJsonPath('data.created_by', $admin->id);
    $api('POST', 'inventory/stock-in', $stockInput, 'workflow-stock-in-01')->assertCreated()->assertExactJson($stock->json());
    $assertBalance($sourceId, physical: 20, reserved: 0, available: 20);
    $api('GET', 'inventory/movements?product_id='.$productId)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $stock->json('data.id'));

    // A pending order reserves six units, without changing physical stock.
    $orderInput = ['warehouse_id' => $sourceId, 'items' => [['product_id' => $productId, 'quantity' => 6]]];
    $order = $api('POST', 'orders', $orderInput, 'workflow-order-01')->assertCreated()
        ->assertJsonPath('data.status', 'pending')->assertJsonPath('data.created_by', $admin->id)
        ->assertJsonPath('data.total_amount', '119.94')->assertJsonCount(1, 'data.items');
    $orderId = $order->json('data.id');
    $assertBalance($sourceId, physical: 20, reserved: 6, available: 14);
    $api('POST', 'orders', $orderInput, 'workflow-order-01')->assertCreated()->assertExactJson($order->json());
    $assertBalance($sourceId, physical: 20, reserved: 6, available: 14);
    $this->assertDatabaseCount('orders', 1);
    $this->assertDatabaseCount('order_items', 1);

    $api('POST', 'orders/'.$orderId.'/confirm')->assertOk()->assertJsonPath('data.status', 'confirmed');
    $api('POST', 'orders/'.$orderId.'/fulfill')->assertOk()->assertJsonPath('data.status', 'fulfilled');
    $assertBalance($sourceId, physical: 14, reserved: 0, available: 14);
    $api('GET', 'inventory/movements?product_id='.$productId.'&warehouse_id='.$sourceId.'&type=out')
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.order_id', $orderId)
        ->assertJsonPath('data.0.quantity', 6)->assertJsonPath('data.0.created_by', $admin->id);

    // Move four available units with linked, auditable transfer movements.
    $transferInput = ['product_id' => $productId, 'from_warehouse_id' => $sourceId, 'to_warehouse_id' => $destinationId, 'quantity' => 4];
    $transfer = $api('POST', 'inventory/transfers', $transferInput, 'workflow-transfer-01')->assertCreated()->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.type', 'transfer_out')->assertJsonPath('data.0.warehouse_id', $sourceId)->assertJsonPath('data.0.quantity', 4)
        ->assertJsonPath('data.1.type', 'transfer_in')->assertJsonPath('data.1.warehouse_id', $destinationId)->assertJsonPath('data.1.quantity', 4);
    $reference = $transfer->json('data.0.reference_id');
    expect($reference)->toBeUuid();
    $transfer->assertJsonPath('data.1.reference_id', $reference);
    $assertBalance($sourceId, physical: 10, reserved: 0, available: 10);
    $assertBalance($destinationId, physical: 4, reserved: 0, available: 4);
    $api('POST', 'inventory/transfers', $transferInput, 'workflow-transfer-01')->assertCreated()->assertExactJson($transfer->json());
    $assertBalance($sourceId, physical: 10, reserved: 0, available: 10);
    $assertBalance($destinationId, physical: 4, reserved: 0, available: 4);
    $history = $api('GET', 'inventory/movements?product_id='.$productId)->assertOk()->assertJsonCount(4, 'data');
    expect(collect($history->json('data'))->where('reference_id', $reference)->pluck('id')->all())
        ->toBe([$transfer->json('data.0.id'), $transfer->json('data.1.id')]);

    $api('GET', 'orders/'.$orderId)->assertOk()->assertJsonPath('data.status', 'fulfilled')
        ->assertJsonPath('data.total_amount', '119.94')->assertJsonPath('data.items.0.product_id', $productId)
        ->assertJsonPath('data.items.0.product_name', 'Steel hammer')->assertJsonPath('data.items.0.sku', 'HAMMER-001')
        ->assertJsonPath('data.items.0.quantity', 6)->assertJsonPath('data.items.0.unit_price', '19.99')->assertJsonPath('data.items.0.line_total', '119.94');
    $this->assertDatabaseHas('order_items', ['order_id' => $orderId, 'product_id' => $productId, 'quantity' => 6, 'unit_price' => '19.99', 'line_total' => '119.94']);

    // Failures preserve stock and expose a correlation ID, without replay data.
    $invalid = $api('POST', 'inventory/stock-out', ['product_id' => $productId, 'warehouse_id' => $sourceId, 'quantity' => 11])
        ->assertConflict()->assertJsonPath('message', 'Insufficient stock.');
    expect($invalid->json('request_id'))->toBe($invalid->headers->get('X-Request-ID'));
    $unprivileged = User::factory()->create();
    $api('GET', 'orders/'.$orderId, actor: $unprivileged)->assertForbidden()->assertJsonMissingPath('data');
    $api('GET', 'inventory/balances?product_id='.$productId, actor: $unprivileged)->assertForbidden()->assertJsonMissingPath('data');
    $api('POST', 'inventory/stock-in', $stockInput, 'workflow-stock-in-01', $unprivileged)->assertForbidden()->assertJsonMissingPath('data');
    $assertBalance($sourceId, physical: 10, reserved: 0, available: 10);
    $assertBalance($destinationId, physical: 4, reserved: 0, available: 4);
    $api('GET', 'inventory/movements?product_id='.$productId)->assertOk()->assertJsonCount(4, 'data');
    expect(array_unique($requestIds))->toHaveCount(count($requestIds));
});
