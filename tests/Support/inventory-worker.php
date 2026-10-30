<?php

use App\Models\User;
use App\Services\InventoryService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

// This process has its own application and PDO; never trust inherited DB settings.
$connection = DB::connection();
if ($connection->getDriverName() !== 'pgsql' || $connection->getDatabaseName() !== 'stockflow_testing') {
    throw new RuntimeException('Inventory worker requires PostgreSQL stockflow_testing.');
}
if ($connection->selectOne('SELECT current_database() AS name')->name !== 'stockflow_testing') {
    throw new RuntimeException('Inventory worker connected to an unsafe database.');
}
DB::statement("SET lock_timeout = '10s'");
DB::statement("SET statement_timeout = '15s'");
echo json_encode(['pid' => $connection->selectOne('SELECT pg_backend_pid() AS pid')->pid]).PHP_EOL;
flush();

[$script, $operation, $actorId, $productId, $warehouseId, $quantity] = $argv;
$actor = User::findOrFail((int) $actorId);
$inventory = app(InventoryService::class);
try {
    $movement = match ($operation) {
        'in' => $inventory->stockIn($actor, (int) $productId, (int) $warehouseId, (int) $quantity),
        'out' => $inventory->stockOut($actor, (int) $productId, (int) $warehouseId, (int) $quantity),
    };
    echo json_encode(['status' => 201, 'movement_id' => $movement->id]).PHP_EOL;
} catch (HttpExceptionInterface $exception) {
    echo json_encode(['status' => $exception->getStatusCode(), 'message' => $exception->getMessage()]).PHP_EOL;
}
