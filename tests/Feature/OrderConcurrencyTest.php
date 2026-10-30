<?php

use App\Models\StockBalance;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\OrderService;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

// Committed fixtures are required for the independent worker PDO. TestCase
// checks both database names before DatabaseMigrations can mutate the schema.
uses(DatabaseMigrations::class);

test('competing order creation waits on product locks and cannot over-reserve', function (bool $multipleProducts): void {
    $admin = $this->administrator();
    $warehouse = Warehouse::factory()->create();
    $balances = StockBalance::factory()->count($multipleProducts ? 2 : 1)->create(['warehouse_id' => $warehouse->id, 'quantity' => 10]);
    $lines = $balances->map(fn (StockBalance $balance): array => ['product_id' => $balance->product_id, 'quantity' => 7])->all();
    $data = ['warehouse_id' => $warehouse->id, 'items' => $lines];
    $workerData = array_replace($data, ['items' => array_reverse($lines)]);
    $process = orderWorker('create', $admin, $workerData);
    DB::beginTransaction();
    try {
        $order = app(OrderService::class)->create($admin, $data);
        $process->start();
        orderAssertBlocked($process, 'products');
        DB::commit();
        $process->wait();
        expect($process->isSuccessful())->toBeTrue($process->getErrorOutput().$process->getOutput());
        expect(orderWorkerResult($process)['status'])->toBe(409);
        $this->assertDatabaseCount('orders', 1);
        expect($order->fresh()->status)->toBe('pending');
        foreach ($balances as $balance) {
            expect($balance->fresh()->quantity)->toBe(10);
            expect($balance->fresh()->reserved_quantity)->toBe(7);
        }
        $this->assertDatabaseCount('stock_movements', 0);
    } finally {
        if (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        $process->stop();
    }
})->with([false, true]);

test('conflicting order cancellation and fulfillment serialize on the order row', function (string $first, string $second): void {
    $admin = $this->administrator();
    $balance = StockBalance::factory()->create(['quantity' => 10]);
    $orders = app(OrderService::class);
    $order = $orders->create($admin, ['warehouse_id' => $balance->warehouse_id, 'items' => [['product_id' => $balance->product_id, 'quantity' => 7]]]);
    $orders->confirm($admin, $order);
    $process = orderWorker($second, $admin, ['order_id' => $order->id]);
    DB::beginTransaction();
    try {
        $orders->{$first}($admin, $order);
        $process->start();
        orderAssertBlocked($process, 'orders');
        DB::commit();
        $process->wait();
        expect($process->isSuccessful())->toBeTrue($process->getErrorOutput().$process->getOutput());
        expect(orderWorkerResult($process)['status'])->toBe(409);
        expect($order->fresh()->status)->toBe($first === 'cancel' ? 'cancelled' : 'fulfilled');
        expect($balance->fresh()->reserved_quantity)->toBe(0);
        expect($balance->fresh()->quantity)->toBe($first === 'cancel' ? 10 : 3);
        $this->assertDatabaseCount('stock_movements', $first === 'cancel' ? 0 : 1);
        if ($first === 'fulfill') {
            $this->assertDatabaseHas('stock_movements', ['order_id' => $order->id, 'type' => 'out', 'quantity' => 7]);
        }
    } finally {
        if (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        $process->stop();
    }
})->with([['cancel', 'fulfill'], ['fulfill', 'cancel']]);

/** @param array<string, mixed> $data */
function orderWorker(string $action, User $actor, array $data): Process
{
    $process = new Process([PHP_BINARY, base_path('tests/Support/order-worker.php'), $action, (string) $actor->id, json_encode($data, JSON_THROW_ON_ERROR)], base_path(), [
        'APP_ENV' => 'testing', 'DB_CONNECTION' => 'pgsql', 'DB_DATABASE' => 'stockflow_testing', 'DB_URL' => '',
    ]);
    $process->setTimeout(20);

    return $process;
}

function orderAssertBlocked(Process $process, string $table): void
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
            $waiting = DB::selectOne("SELECT wait_event_type = 'Lock' AND pg_backend_pid() = ANY(pg_blocking_pids(pid)) AND query ILIKE ? AS blocked FROM pg_stat_activity WHERE pid = ?", ['%'.$table.'%for update%', $pid]);
            if ($waiting?->blocked) {
                expect($waiting->blocked)->toBeTrue();

                return;
            }
        }
        if (! $process->isRunning()) {
            throw new RuntimeException('Order worker exited without the expected row-lock wait: '.$process->getErrorOutput().$output);
        }
        usleep(10000);
    } while (microtime(true) < $deadline);

    throw new RuntimeException('Order worker did not wait on the '.$table.' row lock.');
}

/** @return array<string, mixed> */
function orderWorkerResult(Process $process): array
{
    $lines = explode("\n", trim($process->getOutput()));

    return json_decode(end($lines), true, flags: JSON_THROW_ON_ERROR);
}
