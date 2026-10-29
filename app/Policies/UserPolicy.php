<?php

namespace App\Policies;

use App\Models\User;

class UserPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->is_active && $user->checkPermissionTo('users.view', 'web');
    }

    public function view(User $user, User $subject): bool
    {
        return $this->viewAny($user);
    }

    public function update(User $user, User $subject): bool
    {
        return $user->is_active && $user->checkPermissionTo('users.update', 'web');
    }

    public function assignRoles(User $user, User $subject): bool
    {
        return $user->is_active && $user->id !== $subject->id && $user->checkPermissionTo('roles.assign', 'web');
    }
}
