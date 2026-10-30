<?php

use App\Models\Order;
use App\Models\User;
use App\Services\OrderService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$connection = DB::connection();
if ($connection->getDriverName() !== 'pgsql' || $connection->getDatabaseName() !== 'stockflow_testing') {
    throw new RuntimeException('Order worker requires PostgreSQL stockflow_testing.');
}
if ($connection->selectOne('SELECT current_database() AS name')->name !== 'stockflow_testing') {
    throw new RuntimeException('Order worker connected to an unsafe database.');
}
DB::statement("SET lock_timeout = '10s'");
DB::statement("SET statement_timeout = '15s'");
echo json_encode(['pid' => $connection->selectOne('SELECT pg_backend_pid() AS pid')->pid]).PHP_EOL;
flush();

[$script, $action, $actorId, $json] = $argv;
$data = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
$actor = User::findOrFail((int) $actorId);
$orders = app(OrderService::class);
try {
    $order = match ($action) {
        'create' => $orders->create($actor, $data),
        'cancel' => $orders->cancel($actor, Order::findOrFail($data['order_id'])),
        'fulfill' => $orders->fulfill($actor, Order::findOrFail($data['order_id'])),
    };
    echo json_encode(['status' => $action === 'create' ? 201 : 200, 'order_id' => $order->id, 'order_status' => $order->status]).PHP_EOL;
} catch (HttpExceptionInterface $exception) {
    echo json_encode(['status' => $exception->getStatusCode(), 'message' => $exception->getMessage()]).PHP_EOL;
}
