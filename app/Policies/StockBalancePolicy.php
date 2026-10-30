<?php

namespace App\Policies;

use App\Models\User;

class StockBalancePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->is_active && $user->checkPermissionTo('inventory.view', 'web');
    }
}
