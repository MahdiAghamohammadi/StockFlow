<?php

namespace App\Policies;

use App\Models\User;
use App\Models\Warehouse;

class WarehousePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->is_active && $user->checkPermissionTo('warehouses.view', 'web');
    }

    public function view(User $user, Warehouse $warehouse): bool
    {
        return $user->is_active && $user->checkPermissionTo('warehouses.view', 'web');
    }

    public function create(User $user): bool
    {
        return $user->is_active && $user->checkPermissionTo('warehouses.create', 'web');
    }

    public function update(User $user, Warehouse $warehouse): bool
    {
        return $user->is_active && $user->checkPermissionTo('warehouses.update', 'web');
    }

    public function delete(User $user, Warehouse $warehouse): bool
    {
        return $user->is_active && $user->checkPermissionTo('warehouses.delete', 'web');
    }
}
