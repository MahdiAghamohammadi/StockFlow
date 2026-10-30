<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\CatalogIndexRequest;
use App\Http\Requests\StoreProductRequest;
use App\Http\Requests\UpdateProductRequest;
use App\Http\Resources\ProductResource;
use App\Models\Product;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class ProductController extends Controller
{
    public function index(CatalogIndexRequest $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', Product::class);
        $query = Product::query()->with('category');
        if ($request->filled('search')) {
            $query->where('name', 'ilike', '%'.$request->validated('search').'%');
        }
        if ($request->has('is_active')) {
            $query->where('is_active', $request->boolean('is_active'));
        }
        if ($request->filled('category_id')) {
            $query->where('category_id', $request->validated('category_id'));
        }

        return ProductResource::collection($query->orderBy('id')->paginate($request->integer('per_page', 15))->withQueryString());
    }

    public function store(StoreProductRequest $request): ProductResource
    {
        try {
            $model = DB::transaction(fn () => Product::create($request->validated()));
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['sku' => 'This sku has already been taken.']);
        }

        return new ProductResource($model->refresh()->load('category'));
    }

    public function show(Product $product): ProductResource
    {
        Gate::authorize('view', $product);

        return new ProductResource($product->load('category'));
    }

    public function update(UpdateProductRequest $request, Product $product): ProductResource
    {
        $product->update($request->validated());

        return new ProductResource($product->refresh()->load('category'));
    }

    public function destroy(Product $product): Response
    {
        Gate::authorize('delete', $product);
        try {
            DB::transaction(fn () => $product->delete());
        } catch (QueryException $exception) {
            if ($exception->getCode() !== '23503') {
                throw $exception;
            }
            abort(409, 'Cannot delete a product referenced by inventory or order data.');
        }

        return response()->noContent();
    }
}
