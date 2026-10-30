<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\CatalogIndexRequest;
use App\Http\Requests\StoreWarehouseRequest;
use App\Http\Requests\UpdateWarehouseRequest;
use App\Http\Resources\WarehouseResource;
use App\Models\Warehouse;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class WarehouseController extends Controller
{
    public function index(CatalogIndexRequest $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', Warehouse::class);
        $query = Warehouse::query();
        if ($request->filled('search')) {
            $query->where('name', 'ilike', '%'.$request->validated('search').'%');
        }
        if ($request->has('is_active')) {
            $query->where('is_active', $request->boolean('is_active'));
        }

        return WarehouseResource::collection($query->orderBy('id')->paginate($request->integer('per_page', 15))->withQueryString());
    }

    public function store(StoreWarehouseRequest $request): WarehouseResource
    {
        try {
            $model = DB::transaction(fn () => Warehouse::create($request->validated()));
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['code' => 'This code has already been taken.']);
        }

        return new WarehouseResource($model->refresh());
    }

    public function show(Warehouse $warehouse): WarehouseResource
    {
        Gate::authorize('view', $warehouse);

        return new WarehouseResource($warehouse);
    }

    public function update(UpdateWarehouseRequest $request, Warehouse $warehouse): WarehouseResource
    {
        $warehouse->update($request->validated());

        return new WarehouseResource($warehouse->refresh());
    }

    public function destroy(Warehouse $warehouse): Response
    {
        Gate::authorize('delete', $warehouse);
        try {
            DB::transaction(fn () => $warehouse->delete());
        } catch (QueryException $exception) {
            if ($exception->getCode() !== '23503') {
                throw $exception;
            }
            abort(409, 'Cannot delete a warehouse referenced by inventory or order data.');
        }

        return response()->noContent();
    }
}
