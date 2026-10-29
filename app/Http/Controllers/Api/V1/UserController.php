<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\PaginationRequest;
use App\Http\Requests\SyncUserRolesRequest;
use App\Http\Requests\UpdateUserRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Services\AccessManagementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

class UserController extends Controller
{
    public function index(PaginationRequest $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', User::class);

        return UserResource::collection(User::with(['roles.permissions', 'permissions'])->orderBy('id')->paginate($request->integer('per_page', 15))->withQueryString());
    }

    public function show(User $user): UserResource
    {
        Gate::authorize('view', $user);

        return new UserResource($user->load(['roles.permissions', 'permissions']));
    }

    public function update(UpdateUserRequest $request, User $user, AccessManagementService $access): UserResource
    {
        return new UserResource($access->updateUser($request->user(), $user, $request->validated())->load(['roles.permissions', 'permissions']));
    }

    public function syncRoles(SyncUserRolesRequest $request, User $user, AccessManagementService $access): JsonResponse
    {
        $user = $access->syncUserRoles($request->user(), $user, $request->validated('role_ids'));

        return response()->json(['data' => ['user_id' => $user->id, 'role_ids' => $user->roles->pluck('id')]]);
    }
}
