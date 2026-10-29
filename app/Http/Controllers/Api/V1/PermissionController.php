<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\PaginationRequest;
use App\Http\Resources\PermissionResource;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Spatie\Permission\Models\Permission;

class PermissionController extends Controller
{
    public function __invoke(PaginationRequest $request): AnonymousResourceCollection
    {
        Gate::authorize('permissions.view');

        return PermissionResource::collection(Permission::where('guard_name', 'web')->orderBy('id')->paginate($request->integer('per_page', 15))->withQueryString());
    }
}
