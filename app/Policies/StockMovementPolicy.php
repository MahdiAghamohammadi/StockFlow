<?php

namespace App\Policies;

use App\Models\User;

class StockMovementPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->is_active && $user->checkPermissionTo('inventory.view', 'web');
    }

    public function stockIn(User $user): bool
    {
        return $user->is_active && $user->checkPermissionTo('inventory.stock_in', 'web');
    }

    public function stockOut(User $user): bool
    {
        return $user->is_active && $user->checkPermissionTo('inventory.stock_out', 'web');
    }

    public function transfer(User $user): bool
    {
        return $user->is_active && $user->checkPermissionTo('inventory.transfer', 'web');
    }
}
