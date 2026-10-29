<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class AccessManagementService
{
    public const int LOCK_KEY = 20260202;

    /** @param array{name?: string, email?: string, is_active?: bool} $data */
    public function updateUser(User $actor, User $user, array $data): User
    {
        try {
            return DB::transaction(function () use ($actor, $user, $data): User {
                $this->lockManagement();
                Gate::forUser($actor->fresh())->authorize('update', $user);
                $user = User::lockForUpdate()->findOrFail($user->id);

                if (array_key_exists('is_active', $data) && ! $data['is_active']) {
                    $this->protectLastAdministrator($user);
                }

                $user->fill(array_intersect_key($data, array_flip(['name', 'email'])));
                if (array_key_exists('email', $data) && $user->isDirty('email')) {
                    $user->email_verified_at = null;
                }
                if (array_key_exists('is_active', $data)) {
                    $user->is_active = $data['is_active'];
                }
                $user->save();
                if (! $user->is_active) {
                    $user->tokens()->delete();
                }

                return $user;
            });
        } catch (UniqueConstraintViolationException $exception) {
            throw ValidationException::withMessages(['email' => 'The email has already been taken.']);
        }
    }

    /** @param list<int> $roleIds */
    public function syncUserRoles(User $actor, User $user, array $roleIds): User
    {
        return DB::transaction(function () use ($actor, $user, $roleIds): User {
            $this->lockManagement();
            $actor = $actor->fresh();
            Gate::forUser($actor)->authorize('assignRoles', $user);
            $user = User::lockForUpdate()->findOrFail($user->id);
            $roles = Role::where('guard_name', 'web')->whereIn('id', $roleIds)->with('permissions')->get();
            if ($roles->count() !== count($roleIds)) {
                throw ValidationException::withMessages(['role_ids' => 'One or more roles are invalid.']);
            }
            $this->authorizePermissions($actor, $roles->flatMap->permissions->pluck('name')->unique());
            if ($roles->contains('name', 'admin') && ! $actor->hasRole('admin', 'web')) {
                abort(403, 'Only an administrator may assign the admin role.');
            }
            if (! $roles->contains('name', 'admin')) {
                $this->protectLastAdministrator($user);
            }
            $user->syncRoles($roles);
            $this->invalidatePermissions();

            return $user;
        });
    }

    /** @param array{name: string, permissions: list<string>} $data */
    public function createRole(User $actor, array $data): Role
    {
        try {
            return DB::transaction(function () use ($actor, $data): Role {
                $this->lockManagement();
                $actor = $actor->fresh();
                Gate::forUser($actor)->authorize('create', Role::class);
                $this->authorizePermissions($actor, collect($data['permissions']));
                $role = Role::create(['name' => $data['name'], 'guard_name' => 'web']);
                $role->syncPermissions($data['permissions']);
                $this->invalidatePermissions();

                return $role;
            });
        } catch (UniqueConstraintViolationException $exception) {
            throw ValidationException::withMessages(['name' => 'The name has already been taken.']);
        }
    }

    /** @param array{name: string, permissions: list<string>} $data */
    public function updateRole(User $actor, Role $role, array $data): Role
    {
        try {
            return DB::transaction(function () use ($actor, $role, $data): Role {
                $this->lockManagement();
                $actor = $actor->fresh();
                $role = Role::lockForUpdate()->findOrFail($role->id);
                Gate::forUser($actor)->authorize('update', $role);
                $this->protectSystemRole($role);
                $this->authorizePermissions($actor, $role->permissions->pluck('name')->merge($data['permissions'])->unique());
                $role->name = $data['name'];
                $role->save();
                $role->syncPermissions($data['permissions']);
                $this->invalidatePermissions();

                return $role;
            });
        } catch (UniqueConstraintViolationException $exception) {
            throw ValidationException::withMessages(['name' => 'The name has already been taken.']);
        }
    }

    public function deleteRole(User $actor, Role $role): void
    {
        DB::transaction(function () use ($actor, $role): void {
            $this->lockManagement();
            $actor = $actor->fresh();
            $role = Role::lockForUpdate()->findOrFail($role->id);
            Gate::forUser($actor)->authorize('delete', $role);
            $this->protectSystemRole($role);
            $this->authorizePermissions($actor, $role->permissions->pluck('name'));
            $role->delete();
            $this->invalidatePermissions();
        });
    }

    public function bootstrapAdministrator(string $email): void
    {
        DB::transaction(function () use ($email): void {
            $this->lockManagement();
            if (User::role('admin', 'web')->exists()) {
                throw ValidationException::withMessages(['email' => 'An administrator already exists.']);
            }
            $user = User::where('email', $email)->where('is_active', true)->lockForUpdate()->first();
            if (! $user) {
                throw ValidationException::withMessages(['email' => 'An existing active user is required.']);
            }
            $user->assignRole(Role::findByName('admin', 'web'));
            $this->invalidatePermissions();
        });
    }

    private function lockManagement(): void
    {
        DB::select('SELECT pg_advisory_xact_lock(?)', [self::LOCK_KEY]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function protectLastAdministrator(User $user): void
    {
        if ($user->is_active && $user->hasRole('admin', 'web') && User::where('is_active', true)->role('admin', 'web')->count() <= 1) {
            abort(409, 'The last active administrator cannot be removed or deactivated.');
        }
    }

    private function protectSystemRole(Role $role): void
    {
        if (in_array($role->name, config('access.system_roles'), true)) {
            abort(409, 'System roles cannot be changed or deleted.');
        }
    }

    /** @param Collection<int, string> $permissions */
    private function authorizePermissions(User $actor, Collection $permissions): void
    {
        if ($permissions->diff($actor->getAllPermissions()->pluck('name'))->isNotEmpty()) {
            abort(403, 'You may only manage permissions you hold.');
        }
    }

    private function invalidatePermissions(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        DB::afterCommit(fn () => app(PermissionRegistrar::class)->forgetCachedPermissions());
    }
}
