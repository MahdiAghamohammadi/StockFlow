<?php

use App\Models\StockBalance;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Symfony\Component\Process\Process;

// Fixtures and tokens must be committed for the worker PDO. TestCase verifies
// both database names before this trait may refresh the disposable test schema.
uses(DatabaseMigrations::class);

test('concurrent identical keyed HTTP submissions execute inventory or order creation once', function (string $path): void {
    $admin = $this->administrator();
    $balance = StockBalance::factory()->create(['quantity' => 10]);
    $payload = $path === '/api/v1/orders'
        ? ['warehouse_id' => $balance->warehouse_id, 'items' => [['product_id' => $balance->product_id, 'quantity' => 3]]]
        : ['product_id' => $balance->product_id, 'warehouse_id' => $balance->warehouse_id, 'quantity' => 3];
    $headers = $this->bearerHeaders($admin) + ['Idempotency-Key' => 'concurrent-retry-1'];
    $process = retryWorker($admin, $path, $payload, $headers);
    DB::beginTransaction();
    try {
        $first = $this->postJson($path, $payload, $headers)->assertCreated();
        $process->start();
        retryAssertBlocked($process, '%insert into "idempotency_records"%');
        DB::commit();
        $result = retryWorkerResult($process);
        expect($result['status'])->toBe(201);
        expect($result['payload'])->toEqual($first->json());
        $this->assertDatabaseCount('idempotency_records', 1);
        if ($path === '/api/v1/orders') {
            expect($balance->fresh()->quantity)->toBe(10);
            expect($balance->fresh()->reserved_quantity)->toBe(3);
            $this->assertDatabaseCount('orders', 1);
            $this->assertDatabaseCount('stock_movements', 0);
        } else {
            expect($balance->fresh()->quantity)->toBe(13);
            $this->assertDatabaseCount('stock_movements', 1);
        }
    } finally {
        if (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        $process->stop();
    }
})->with(['/api/v1/inventory/stock-in', '/api/v1/orders']);

test('a concurrent retry succeeds when the first claimed transaction rolls back', function (): void {
    $admin = $this->administrator();
    $balance = StockBalance::factory()->create(['quantity' => 10]);
    $payload = ['product_id' => $balance->product_id, 'warehouse_id' => $balance->warehouse_id, 'quantity' => 3];
    $headers = $this->bearerHeaders($admin) + ['Idempotency-Key' => 'rollback-retry-001'];
    $process = retryWorker($admin, '/api/v1/inventory/stock-in', $payload, $headers);
    DB::beginTransaction();
    try {
        $first = $this->postJson('/api/v1/inventory/stock-in', $payload, $headers)->assertCreated();
        $process->start();
        retryAssertBlocked($process, '%insert into "idempotency_records"%');
        DB::rollBack();
        $result = retryWorkerResult($process);
        expect($result['status'])->toBe(201);
        expect($result['payload']['data']['id'])->not->toBe($first->json('data.id'));
        expect($balance->fresh()->quantity)->toBe(13);
        $this->assertDatabaseCount('idempotency_records', 1);
        $this->assertDatabaseCount('stock_movements', 1);
    } finally {
        if (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        $process->stop();
    }
});

test('concurrent changed payload waits for the original then returns 409', function (): void {
    $admin = $this->administrator();
    $balance = StockBalance::factory()->create();
    $payload = ['product_id' => $balance->product_id, 'warehouse_id' => $balance->warehouse_id, 'quantity' => 2];
    $headers = $this->bearerHeaders($admin) + ['Idempotency-Key' => 'concurrent-conflict'];
    $process = retryWorker($admin, '/api/v1/inventory/stock-in', array_replace($payload, ['quantity' => 3]), $headers);
    DB::beginTransaction();
    try {
        $this->postJson('/api/v1/inventory/stock-in', $payload, $headers)->assertCreated();
        $process->start();
        retryAssertBlocked($process, '%insert into "idempotency_records"%');
        DB::commit();
        $result = retryWorkerResult($process);
        expect($result['status'])->toBe(409);
        expect($result['payload'])->not->toHaveKey('data');
        expect($balance->fresh()->quantity)->toBe(12);
        $this->assertDatabaseCount('idempotency_records', 1);
        $this->assertDatabaseCount('stock_movements', 1);
    } finally {
        if (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        $process->stop();
    }
});

test('different keys remain independent and serialize through the existing product lock', function (): void {
    $admin = $this->administrator();
    $balance = StockBalance::factory()->create();
    $payload = ['product_id' => $balance->product_id, 'warehouse_id' => $balance->warehouse_id, 'quantity' => 2];
    $headers = $this->bearerHeaders($admin) + ['Idempotency-Key' => 'independent-key-1'];
    $process = retryWorker($admin, '/api/v1/inventory/stock-in', array_replace($payload, ['quantity' => 3]), array_replace($headers, ['Idempotency-Key' => 'independent-key-2']));
    DB::beginTransaction();
    try {
        $this->postJson('/api/v1/inventory/stock-in', $payload, $headers)->assertCreated();
        $process->start();
        retryAssertBlocked($process, '%products%for update%');
        DB::commit();
        expect(retryWorkerResult($process)['status'])->toBe(201);
        expect($balance->fresh()->quantity)->toBe(15);
        $this->assertDatabaseCount('idempotency_records', 2);
        $this->assertDatabaseCount('stock_movements', 2);
    } finally {
        if (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        $process->stop();
    }
});

test('replay rechecks role permissions or active status revoked while waiting on a key', function (bool $deactivate): void {
    $this->administrator();
    $role = Role::create(['name' => 'retry-stock-clerk', 'guard_name' => 'web']);
    $role->givePermissionTo('inventory.stock_in');
    $actor = User::factory()->create();
    $actor->assignRole($role);
    $balance = StockBalance::factory()->create();
    $payload = ['product_id' => $balance->product_id, 'warehouse_id' => $balance->warehouse_id, 'quantity' => 2];
    $headers = $this->bearerHeaders($actor) + ['Idempotency-Key' => 'revoked-during-wait'];
    $process = retryWorker($actor, '/api/v1/inventory/stock-in', $payload, $headers);
    DB::beginTransaction();
    try {
        $this->postJson('/api/v1/inventory/stock-in', $payload, $headers)->assertCreated();
        if ($deactivate) {
            $actor->forceFill(['is_active' => false])->save();
        } else {
            $role->revokePermissionTo('inventory.stock_in');
        }
        $process->start();
        retryAssertBlocked($process, '%insert into "idempotency_records"%');
        DB::commit();
        $result = retryWorkerResult($process);
        expect($result['status'])->toBe($deactivate ? 401 : 403);
        expect($result['payload'])->not->toHaveKey('data');
        expect($balance->fresh()->quantity)->toBe(12);
        $this->assertDatabaseCount('idempotency_records', 1);
        $this->assertDatabaseCount('stock_movements', 1);
    } finally {
        if (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        $process->stop();
    }
})->with([false, true]);

/** @param array<string, mixed> $payload
 * @param  array<string, string>  $headers
 */
function retryWorker(User $actor, string $path, array $payload, array $headers): Process
{
    // Separate committed tokens avoid waiting on Sanctum last_used_at writes
    // before the request reaches the idempotency or product lock.
    $headers['Authorization'] = 'Bearer '.$actor->createToken('concurrent-retry')->plainTextToken;
    $process = new Process([PHP_BINARY, base_path('tests/Support/idempotency-worker.php')], base_path(), [
        'APP_ENV' => 'testing', 'APP_DEBUG' => 'false', 'DB_CONNECTION' => 'pgsql', 'DB_DATABASE' => 'stockflow_testing', 'DB_URL' => '', 'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array',
    ]);
    $process->setInput(json_encode(['path' => $path, 'payload' => $payload, 'authorization' => $headers['Authorization'], 'key' => $headers['Idempotency-Key']], JSON_THROW_ON_ERROR));
    $process->setTimeout(20);

    return $process;
}

function retryAssertBlocked(Process $process, string $queryPattern): void
{
    $deadline = microtime(true) + 5;
    $pid = null;
    do {
        $output = $process->getOutput();
        if ($pid === null && str_contains($output, "\n")) {
            $pid = json_decode(explode("\n", $output)[0], true, flags: JSON_THROW_ON_ERROR)['pid'];
            expect($pid)->not->toBe(DB::selectOne('SELECT pg_backend_pid() AS pid')->pid);
        }
        if ($pid !== null) {
            DB::select('SELECT pg_stat_clear_snapshot()');
            $waiting = DB::selectOne("SELECT wait_event_type = 'Lock' AND pg_backend_pid() = ANY(pg_blocking_pids(pid)) AND query ILIKE ? AS blocked FROM pg_stat_activity WHERE pid = ?", [$queryPattern, $pid]);
            if ($waiting?->blocked) {
                expect($waiting->blocked)->toBeTrue();

                return;
            }
        }
        if (! $process->isRunning()) {
            throw new RuntimeException('Retry worker exited before the expected lock wait: '.$process->getErrorOutput().$output);
        }
        usleep(10000);
    } while (microtime(true) < $deadline);

    throw new RuntimeException('Retry worker did not wait on the expected PostgreSQL lock: '.json_encode(DB::selectOne('SELECT query, wait_event_type, pg_blocking_pids(pid) AS blockers FROM pg_stat_activity WHERE pid = ?', [$pid])));
}

/** @return array<string, mixed> */
function retryWorkerResult(Process $process): array
{
    $process->wait();
    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput().$process->getOutput());
    $lines = explode("\n", trim($process->getOutput()));

    return json_decode(end($lines), true, flags: JSON_THROW_ON_ERROR);
}
