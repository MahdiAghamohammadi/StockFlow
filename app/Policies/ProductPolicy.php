<?php

namespace App\Policies;

use App\Models\Product;
use App\Models\User;

class ProductPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->is_active && $user->checkPermissionTo('products.view', 'web');
    }

    public function view(User $user, Product $product): bool
    {
        return $user->is_active && $user->checkPermissionTo('products.view', 'web');
    }

    public function create(User $user): bool
    {
        return $user->is_active && $user->checkPermissionTo('products.create', 'web');
    }

    public function update(User $user, Product $product): bool
    {
        return $user->is_active && $user->checkPermissionTo('products.update', 'web');
    }

    public function delete(User $user, Product $product): bool
    {
        return $user->is_active && $user->checkPermissionTo('products.delete', 'web');
    }
}
