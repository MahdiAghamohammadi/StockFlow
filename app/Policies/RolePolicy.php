<?php

namespace App\Policies;

use App\Models\User;
use Spatie\Permission\Models\Role;

class RolePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->is_active && $user->checkPermissionTo('roles.view', 'web');
    }

    public function create(User $user): bool
    {
        return $user->is_active && $user->checkPermissionTo('roles.create', 'web');
    }

    public function update(User $user, Role $role): bool
    {
        return $role->guard_name === 'web' && $user->is_active && $user->checkPermissionTo('roles.update', 'web');
    }

    public function delete(User $user, Role $role): bool
    {
        return $role->guard_name === 'web' && $user->is_active && $user->checkPermissionTo('roles.delete', 'web');
    }
}
