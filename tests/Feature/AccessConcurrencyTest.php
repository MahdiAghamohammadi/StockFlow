<?php

use App\Models\User;
use App\Services\AccessManagementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

test('management writes hold a transaction advisory lock against another PostgreSQL connection', function (): void {
    $admin = $this->administrator();
    $other = User::factory()->administrator()->create();
    config(['database.connections.lock_probe' => config('database.connections.pgsql')]);

    app(AccessManagementService::class)->syncUserRoles($admin, $other, []);

    try {
        $acquired = DB::connection('lock_probe')->transaction(fn () => DB::connection('lock_probe')->selectOne(
            'SELECT pg_try_advisory_xact_lock(?) AS acquired', [AccessManagementService::LOCK_KEY]
        )->acquired);

        expect($acquired)->toBeFalse();
        expect($other->fresh()->hasRole('admin', 'web'))->toBeFalse();
        $this->patchJson('/api/v1/users/'.$admin->id, ['is_active' => false], $this->bearerHeaders($admin))->assertConflict();
        expect($admin->fresh()->is_active)->toBeTrue();
    } finally {
        DB::purge('lock_probe');
    }
});
