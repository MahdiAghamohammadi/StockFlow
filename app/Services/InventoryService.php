<?php

namespace App\Services;

use App\Models\Product;
use App\Models\StockBalance;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class InventoryService
{
    public function stockIn(User $actor, int $productId, int $warehouseId, int $quantity): StockMovement
    {
        return DB::transaction(function () use ($actor, $productId, $warehouseId, $quantity): StockMovement {
            $this->lockProduct($productId, $quantity);
            Gate::forUser($actor->fresh())->authorize('stockIn', StockMovement::class);
            $this->lockWarehouses(['warehouse_id' => $warehouseId]);
            $balance = $this->balance($productId, $warehouseId);
            $this->ensureCapacity($balance, $quantity);
            $balance->quantity += $quantity;
            $balance->save();

            return $this->movement($actor, $balance, 'in', $quantity);
        });
    }

    public function stockOut(User $actor, int $productId, int $warehouseId, int $quantity): StockMovement
    {
        return DB::transaction(function () use ($actor, $productId, $warehouseId, $quantity): StockMovement {
            $this->lockProduct($productId, $quantity);
            Gate::forUser($actor->fresh())->authorize('stockOut', StockMovement::class);
            $this->lockWarehouses(['warehouse_id' => $warehouseId]);
            $balance = $this->balance($productId, $warehouseId);
            $this->ensureAvailable($balance, $quantity);
            $balance->quantity -= $quantity;
            $balance->save();

            return $this->movement($actor, $balance, 'out', $quantity);
        });
    }

    /** @return Collection<int, StockMovement> */
    public function transfer(User $actor, int $productId, int $fromWarehouseId, int $toWarehouseId, int $quantity): Collection
    {
        return DB::transaction(function () use ($actor, $productId, $fromWarehouseId, $toWarehouseId, $quantity): Collection {
            $this->lockProduct($productId, $quantity);
            Gate::forUser($actor->fresh())->authorize('transfer', StockMovement::class);
            if ($fromWarehouseId === $toWarehouseId) {
                throw ValidationException::withMessages(['to_warehouse_id' => 'The destination must differ from the source warehouse.']);
            }
            $this->lockWarehouses(['from_warehouse_id' => $fromWarehouseId, 'to_warehouse_id' => $toWarehouseId]);
            $source = $this->balance($productId, $fromWarehouseId);
            $destination = $this->balance($productId, $toWarehouseId);
            $this->ensureAvailable($source, $quantity);
            $this->ensureCapacity($destination, $quantity);
            $source->quantity -= $quantity;
            $destination->quantity += $quantity;
            $source->save();
            $destination->save();
            $reference = (string) Str::uuid();

            return new Collection([
                $this->movement($actor, $source, 'transfer_out', $quantity, $reference),
                $this->movement($actor, $destination, 'transfer_in', $quantity, $reference),
            ]);
        });
    }

    private function lockProduct(int $productId, int $quantity): void
    {
        // Every writer takes this lock before reading or creating balances.
        $product = Product::whereKey($productId)->lockForUpdate()->first();
        if (! $product || ! $product->is_active) {
            throw ValidationException::withMessages(['product_id' => 'An active product is required.']);
        }
        if ($quantity < 1) {
            throw ValidationException::withMessages(['quantity' => 'Quantity must be a positive whole number.']);
        }
    }

    /** @param array<string, int> $ids */
    private function lockWarehouses(array $ids): void
    {
        // Shared locks prevent deactivation/deletion during a movement. Ordering
        // is consistent for transfers; other products may use the same warehouses.
        $warehouses = Warehouse::whereIn('id', array_values($ids))->orderBy('id')->sharedLock()->get()->keyBy('id');
        foreach ($ids as $field => $id) {
            if (! $warehouses->get($id)?->is_active) {
                throw ValidationException::withMessages([$field => 'An active warehouse is required.']);
            }
        }
    }

    private function balance(int $productId, int $warehouseId): StockBalance
    {
        return StockBalance::where('product_id', $productId)->where('warehouse_id', $warehouseId)->lockForUpdate()->first()
            ?? new StockBalance(['product_id' => $productId, 'warehouse_id' => $warehouseId, 'quantity' => 0]);
    }

    private function ensureAvailable(StockBalance $balance, int $quantity): void
    {
        abort_if($balance->quantity < $quantity, 409, 'Insufficient stock.');
    }

    private function ensureCapacity(StockBalance $balance, int $quantity): void
    {
        // Subtract before adding so PHP never promotes overflowing integers to float.
        abort_if($quantity > PHP_INT_MAX - $balance->quantity, 409, 'Stock balance would exceed the maximum quantity.');
    }

    private function movement(User $actor, StockBalance $balance, string $type, int $quantity, ?string $reference = null): StockMovement
    {
        return StockMovement::create([
            'product_id' => $balance->product_id,
            'warehouse_id' => $balance->warehouse_id,
            'type' => $type,
            'quantity' => $quantity,
            'reference_id' => $reference,
            'created_by' => $actor->id,
        ]);
    }
}
