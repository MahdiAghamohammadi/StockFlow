<?php

namespace App\Policies;

use App\Models\Order;
use App\Models\User;

class OrderPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->is_active && $user->checkPermissionTo('orders.view', 'web');
    }

    public function view(User $user, Order $order): bool
    {
        return $user->is_active && $user->checkPermissionTo('orders.view', 'web');
    }

    public function create(User $user): bool
    {
        return $user->is_active && $user->checkPermissionTo('orders.create', 'web');
    }

    public function confirm(User $user, Order $order): bool
    {
        return $user->is_active && $user->checkPermissionTo('orders.confirm', 'web');
    }

    public function fulfill(User $user, Order $order): bool
    {
        return $user->is_active && $user->checkPermissionTo('orders.fulfill', 'web');
    }

    public function cancel(User $user, Order $order): bool
    {
        return $user->is_active && $user->checkPermissionTo('orders.cancel', 'web');
    }
}
