<?php

use App\Models\Product;
use App\Models\StockBalance;
use App\Models\StockMovement;
use App\Models\Warehouse;
use App\Services\InventoryService;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

// Unlike RefreshDatabase, fixtures are committed and visible to the worker's PDO.
// Tests\TestCase verifies both database names before this trait can migrate.
uses(DatabaseMigrations::class);

test('competing stock-outs wait on the product row then reject overselling', function (): void {
    $admin = $this->administrator();
    $balance = StockBalance::factory()->create(['quantity' => 10]);
    $process = new Process([PHP_BINARY, base_path('tests/Support/inventory-worker.php'), 'out', (string) $admin->id, (string) $balance->product_id, (string) $balance->warehouse_id, '7'], base_path(), [
        'APP_ENV' => 'testing', 'DB_CONNECTION' => 'pgsql', 'DB_DATABASE' => 'stockflow_testing', 'DB_URL' => '',
    ]);
    $process->setTimeout(20);
    DB::beginTransaction();
    try {
        app(InventoryService::class)->stockOut($admin, $balance->product_id, $balance->warehouse_id, 7);
        $process->start();
        $pid = inventoryWorkerPid($process);
        inventoryAssertWorkerBlocked($process, $pid);
        DB::commit();
        $process->wait();
        expect($process->isSuccessful())->toBeTrue($process->getErrorOutput().$process->getOutput());
        $result = inventoryWorkerResult($process);
        expect($result['status'])->toBe(409);
        expect($result['message'])->toBe('Insufficient stock.');
        expect($balance->fresh()->quantity)->toBe(3);
        $this->assertDatabaseCount('stock_movements', 1);
        $this->assertDatabaseHas('stock_movements', ['type' => 'out', 'quantity' => 7]);
    } finally {
        if (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        $process->stop();
    }
});

test('competing first-time stock-ins create one balance and retain both increments', function (): void {
    $admin = $this->administrator();
    $product = Product::factory()->create();
    $warehouse = Warehouse::factory()->create();
    $this->assertDatabaseCount('stock_balances', 0);
    $process = new Process([PHP_BINARY, base_path('tests/Support/inventory-worker.php'), 'in', (string) $admin->id, (string) $product->id, (string) $warehouse->id, '5'], base_path(), [
        'APP_ENV' => 'testing', 'DB_CONNECTION' => 'pgsql', 'DB_DATABASE' => 'stockflow_testing', 'DB_URL' => '',
    ]);
    $process->setTimeout(20);
    DB::beginTransaction();
    try {
        app(InventoryService::class)->stockIn($admin, $product->id, $warehouse->id, 7);
        $process->start();
        $pid = inventoryWorkerPid($process);
        inventoryAssertWorkerBlocked($process, $pid);
        DB::commit();
        $process->wait();
        expect($process->isSuccessful())->toBeTrue($process->getErrorOutput().$process->getOutput());
        expect(inventoryWorkerResult($process)['status'])->toBe(201);
        $this->assertDatabaseCount('stock_balances', 1);
        expect(StockBalance::firstOrFail()->quantity)->toBe(12);
        $this->assertDatabaseCount('stock_movements', 2);
        expect(StockMovement::orderBy('id')->pluck('quantity')->all())->toBe([7, 5]);
    } finally {
        if (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        $process->stop();
    }
});

function inventoryWorkerPid(Process $process): int
{
    $deadline = microtime(true) + 5;
    do {
        $output = $process->getOutput();
        if (str_contains($output, "\n")) {
            $pid = json_decode(explode("\n", $output)[0], true, flags: JSON_THROW_ON_ERROR)['pid'];
            expect($pid)->not->toBe(DB::selectOne('SELECT pg_backend_pid() AS pid')->pid);

            return $pid;
        }
        if (! $process->isRunning()) {
            throw new RuntimeException('Worker exited before connecting: '.$process->getErrorOutput().$output);
        }
        usleep(10000);
    } while (microtime(true) < $deadline);

    throw new RuntimeException('Worker did not report a PostgreSQL PID.');
}

function inventoryAssertWorkerBlocked(Process $process, int $pid): void
{
    $deadline = microtime(true) + 5;
    do {
        // Activity statistics are otherwise cached within this transaction.
        DB::select('SELECT pg_stat_clear_snapshot()');
        $waiting = DB::selectOne("SELECT wait_event_type = 'Lock' AND pg_backend_pid() = ANY(pg_blocking_pids(pid)) AND query ILIKE '%products%for update%' AS blocked FROM pg_stat_activity WHERE pid = ?", [$pid]);
        if ($waiting?->blocked) {
            expect($waiting->blocked)->toBeTrue();

            return;
        }
        if (! $process->isRunning()) {
            throw new RuntimeException('Worker finished without waiting on the product: '.$process->getErrorOutput().$process->getOutput());
        }
        usleep(10000);
    } while (microtime(true) < $deadline);

    throw new RuntimeException('Worker did not block on the product lock: '.json_encode(DB::selectOne('SELECT query, wait_event_type, pg_blocking_pids(pid) AS blockers FROM pg_stat_activity WHERE pid = ?', [$pid])));
}

/** @return array<string, mixed> */
function inventoryWorkerResult(Process $process): array
{
    $lines = explode("\n", trim($process->getOutput()));

    return json_decode(end($lines), true, flags: JSON_THROW_ON_ERROR);
}
