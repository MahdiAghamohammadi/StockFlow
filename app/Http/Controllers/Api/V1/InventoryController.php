<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\InventoryIndexRequest;
use App\Http\Requests\StockAdjustmentRequest;
use App\Http\Requests\StockTransferRequest;
use App\Http\Resources\StockBalanceResource;
use App\Http\Resources\StockMovementResource;
use App\Models\StockBalance;
use App\Models\StockMovement;
use App\Services\IdempotencyService;
use App\Services\InventoryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class InventoryController extends Controller
{
    public function stockIn(StockAdjustmentRequest $request, InventoryService $inventory, IdempotencyService $idempotency): JsonResponse
    {
        return $idempotency->execute($request, function () use ($request, $inventory): JsonResponse {
            $movement = $inventory->stockIn($request->user(), $request->integer('product_id'), $request->integer('warehouse_id'), $request->integer('quantity'));

            return (new StockMovementResource($movement->load(['product', 'warehouse'])))->response($request);
        });
    }

    public function stockOut(StockAdjustmentRequest $request, InventoryService $inventory, IdempotencyService $idempotency): JsonResponse
    {
        return $idempotency->execute($request, function () use ($request, $inventory): JsonResponse {
            $movement = $inventory->stockOut($request->user(), $request->integer('product_id'), $request->integer('warehouse_id'), $request->integer('quantity'));

            return (new StockMovementResource($movement->load(['product', 'warehouse'])))->response($request);
        });
    }

    public function transfer(StockTransferRequest $request, InventoryService $inventory, IdempotencyService $idempotency): JsonResponse
    {
        return $idempotency->execute($request, function () use ($request, $inventory): JsonResponse {
            $movements = $inventory->transfer($request->user(), $request->integer('product_id'), $request->integer('from_warehouse_id'), $request->integer('to_warehouse_id'), $request->integer('quantity'));

            return StockMovementResource::collection($movements->load(['product', 'warehouse']))->response($request)->setStatusCode(201);
        });
    }

    public function balances(InventoryIndexRequest $request): AnonymousResourceCollection
    {
        $query = StockBalance::with(['product', 'warehouse']);
        foreach (['product_id', 'warehouse_id'] as $field) {
            if ($request->has($field)) {
                $query->where($field, $request->integer($field));
            }
        }

        return StockBalanceResource::collection($query->orderBy('id')->paginate($request->integer('per_page', 15))->withQueryString());
    }

    public function movements(InventoryIndexRequest $request): AnonymousResourceCollection
    {
        $query = StockMovement::with(['product', 'warehouse']);
        foreach (['product_id', 'warehouse_id', 'type'] as $field) {
            if ($request->has($field)) {
                $query->where($field, $request->validated($field));
            }
        }

        return StockMovementResource::collection($query->orderBy('id')->paginate($request->integer('per_page', 15))->withQueryString());
    }
}
