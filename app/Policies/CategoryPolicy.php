<?php

namespace App\Policies;

use App\Models\Category;
use App\Models\User;

class CategoryPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->is_active && $user->checkPermissionTo('categories.view', 'web');
    }

    public function view(User $user, Category $category): bool
    {
        return $user->is_active && $user->checkPermissionTo('categories.view', 'web');
    }

    public function create(User $user): bool
    {
        return $user->is_active && $user->checkPermissionTo('categories.create', 'web');
    }

    public function update(User $user, Category $category): bool
    {
        return $user->is_active && $user->checkPermissionTo('categories.update', 'web');
    }

    public function delete(User $user, Category $category): bool
    {
        return $user->is_active && $user->checkPermissionTo('categories.delete', 'web');
    }
}
