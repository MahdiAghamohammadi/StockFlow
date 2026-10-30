<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class RolesAndPermissionsSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function (): void {
            foreach (config('access.permissions') as $name) {
                Permission::findOrCreate($name, 'web');
            }
            Role::findOrCreate('admin', 'web')->givePermissionTo(config('access.permissions'));
            Role::findOrCreate('staff', 'web')->givePermissionTo(['users.view']);
        });
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
