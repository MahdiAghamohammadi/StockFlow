<?php

use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

uses(LazilyRefreshDatabase::class);

test('application boots with its PostgreSQL database and Sanctum schema', function (): void {
    expect(DB::connection()->getDriverName())->toBe('pgsql');
    expect(Schema::hasTable('personal_access_tokens'))->toBeTrue();
});
