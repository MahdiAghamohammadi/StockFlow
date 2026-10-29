<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\PaginationRequest;
use App\Http\Requests\StoreRoleRequest;
use App\Http\Requests\UpdateRoleRequest;
use App\Http\Resources\RoleResource;
use App\Services\AccessManagementService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Spatie\Permission\Models\Role;

class RoleController extends Controller
{
    public function index(PaginationRequest $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', Role::class);

        return RoleResource::collection(Role::where('guard_name', 'web')->with('permissions')->orderBy('id')->paginate($request->integer('per_page', 15))->withQueryString());
    }

    public function store(StoreRoleRequest $request, AccessManagementService $access): RoleResource
    {
        return new RoleResource($access->createRole($request->user(), $request->validated())->load('permissions'));
    }

    public function update(UpdateRoleRequest $request, Role $role, AccessManagementService $access): RoleResource
    {
        return new RoleResource($access->updateRole($request->user(), $role, $request->validated())->load('permissions'));
    }

    public function destroy(Request $request, Role $role, AccessManagementService $access): Response
    {
        Gate::authorize('delete', $role);
        $access->deleteRole($request->user(), $role);

        return response()->noContent();
    }
}
