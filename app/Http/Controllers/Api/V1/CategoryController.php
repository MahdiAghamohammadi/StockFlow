<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\CatalogIndexRequest;
use App\Http\Requests\StoreCategoryRequest;
use App\Http\Requests\UpdateCategoryRequest;
use App\Http\Resources\CategoryResource;
use App\Models\Category;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class CategoryController extends Controller
{
    public function index(CatalogIndexRequest $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', Category::class);
        $query = Category::query();
        if ($request->filled('search')) {
            $query->where('name', 'ilike', '%'.$request->validated('search').'%');
        }

        return CategoryResource::collection($query->orderBy('id')->paginate($request->integer('per_page', 15))->withQueryString());
    }

    public function store(StoreCategoryRequest $request): CategoryResource
    {
        try {
            $model = DB::transaction(fn () => Category::create($request->validated()));
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['slug' => 'This slug has already been taken.']);
        }

        return new CategoryResource($model->refresh());
    }

    public function show(Category $category): CategoryResource
    {
        Gate::authorize('view', $category);

        return new CategoryResource($category);
    }

    public function update(UpdateCategoryRequest $request, Category $category): CategoryResource
    {
        try {
            DB::transaction(fn () => $category->update($request->validated()));
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['slug' => 'This slug has already been taken.']);
        }

        return new CategoryResource($category->refresh());
    }

    public function destroy(Category $category): Response
    {
        Gate::authorize('delete', $category);
        try {
            DB::transaction(fn () => $category->delete());
        } catch (QueryException $exception) {
            if ($exception->getCode() !== '23503') {
                throw $exception;
            }
            abort(409, 'Cannot delete a category that contains products.');
        }

        return response()->noContent();
    }
}
