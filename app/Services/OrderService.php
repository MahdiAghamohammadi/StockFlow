<?php

namespace App\Services;

use App\Models\Order;
use App\Models\User;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class OrderService
{
    public function __construct(private InventoryService $inventory) {}

    /** @param array{warehouse_id: int, items: list<array{product_id: int, quantity: int}>} $data */
    public function create(User $actor, array $data): Order
    {
        return DB::transaction(function () use ($actor, $data): Order {
            Gate::forUser($actor->fresh())->authorize('create', Order::class);
            $products = $this->inventory->reserve((int) $data['warehouse_id'], $data['items']);
            $total = BigDecimal::of('0.00');
            $items = [];
            foreach ($data['items'] as $line) {
                $product = $products->get($line['product_id']);
                $unitPrice = BigDecimal::of($product->price)->toScale(2);
                $lineTotal = $unitPrice->multipliedBy($line['quantity'])->toScale(2);
                $total = $total->plus($lineTotal);
                if ($lineTotal->isGreaterThan('9999999999999999.99') || $total->isGreaterThan('9999999999999999.99')) {
                    throw ValidationException::withMessages(['items' => 'The order amount exceeds the supported monetary precision.']);
                }
                $items[] = [
                    'product_id' => $product->id,
                    'product_name' => $product->name,
                    'sku' => $product->sku,
                    'quantity' => $line['quantity'],
                    'unit_price' => (string) $unitPrice,
                    'line_total' => (string) $lineTotal,
                ];
            }
            $order = Order::create([
                'created_by' => $actor->id,
                'warehouse_id' => $data['warehouse_id'],
                'status' => 'pending',
                'total_amount' => (string) $total,
            ]);
            $order->items()->createMany($items);

            return $order->load(['items', 'warehouse', 'creator']);
        });
    }

    public function confirm(User $actor, Order $order): Order
    {
        return $this->transition($actor, $order, 'confirm', ['pending'], 'confirmed');
    }

    public function cancel(User $actor, Order $order): Order
    {
        return $this->transition($actor, $order, 'cancel', ['pending', 'confirmed'], 'cancelled');
    }

    public function fulfill(User $actor, Order $order): Order
    {
        return $this->transition($actor, $order, 'fulfill', ['confirmed'], 'fulfilled');
    }

    /** @param list<string> $allowedStatuses */
    private function transition(User $actor, Order $order, string $action, array $allowedStatuses, string $status): Order
    {
        return DB::transaction(function () use ($actor, $order, $action, $allowedStatuses, $status): Order {
            // Existing order first, then InventoryService locks products in ID
            // order, warehouses, and balances. Inventory never locks an order.
            $order = Order::lockForUpdate()->findOrFail($order->id);
            Gate::forUser($actor->fresh())->authorize($action, $order);
            abort_unless(in_array($order->status, $allowedStatuses, true), 409, 'Invalid order status transition.');
            if ($action === 'cancel') {
                $this->inventory->releaseReservation($order);
            } elseif ($action === 'fulfill') {
                $this->inventory->fulfillReservation($actor, $order);
            }
            $order->status = $status;
            $order->save();

            return $order->load(['items', 'warehouse', 'creator']);
        });
    }
}
