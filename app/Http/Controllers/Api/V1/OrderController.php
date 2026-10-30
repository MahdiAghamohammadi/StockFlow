<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\OrderIndexRequest;
use App\Http\Requests\OrderTransitionRequest;
use App\Http\Requests\StoreOrderRequest;
use App\Http\Resources\OrderResource;
use App\Models\Order;
use App\Services\IdempotencyService;
use App\Services\OrderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

class OrderController extends Controller
{
    public function store(StoreOrderRequest $request, OrderService $orders, IdempotencyService $idempotency): JsonResponse
    {
        return $idempotency->execute($request, fn (): JsonResponse => (new OrderResource($orders->create($request->user(), $request->validated())))->response($request));
    }

    public function index(OrderIndexRequest $request): AnonymousResourceCollection
    {
        $query = Order::with(['items', 'warehouse', 'creator']);
        foreach (['status', 'warehouse_id'] as $field) {
            if ($request->has($field)) {
                $query->where($field, $request->validated($field));
            }
        }

        return OrderResource::collection($query->orderBy('id')->paginate($request->integer('per_page', 15))->withQueryString());
    }

    public function show(Order $order): OrderResource
    {
        Gate::authorize('view', $order);

        return new OrderResource($order->load(['items', 'warehouse', 'creator']));
    }

    public function confirm(OrderTransitionRequest $request, Order $order, OrderService $orders): OrderResource
    {
        return new OrderResource($orders->confirm($request->user(), $order));
    }

    public function fulfill(OrderTransitionRequest $request, Order $order, OrderService $orders): OrderResource
    {
        return new OrderResource($orders->fulfill($request->user(), $order));
    }

    public function cancel(OrderTransitionRequest $request, Order $order, OrderService $orders): OrderResource
    {
        return new OrderResource($orders->cancel($request->user(), $order));
    }
}
