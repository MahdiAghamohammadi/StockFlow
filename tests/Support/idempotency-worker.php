<?php

use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(ConsoleKernel::class)->bootstrap();
$connection = DB::connection();
if ($connection->getDriverName() !== 'pgsql' || $connection->getDatabaseName() !== 'stockflow_testing') {
    throw new RuntimeException('Idempotency worker requires PostgreSQL stockflow_testing.');
}
if ($connection->selectOne('SELECT current_database() AS name')->name !== 'stockflow_testing') {
    throw new RuntimeException('Idempotency worker connected to an unsafe database.');
}
DB::statement("SET lock_timeout = '10s'");
DB::statement("SET statement_timeout = '15s'");
echo json_encode(['pid' => $connection->selectOne('SELECT pg_backend_pid() AS pid')->pid]).PHP_EOL;
flush();

// Test credentials stay off the process command line and are never printed.
$data = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
$request = Request::create($data['path'], 'POST', server: [
    'CONTENT_TYPE' => 'application/json',
    'HTTP_ACCEPT' => 'application/json',
    'HTTP_AUTHORIZATION' => $data['authorization'],
    'HTTP_IDEMPOTENCY_KEY' => $data['key'],
], content: json_encode($data['payload'], JSON_THROW_ON_ERROR));
$kernel = app(HttpKernel::class);
$response = $kernel->handle($request);
echo json_encode(['status' => $response->getStatusCode(), 'payload' => json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR)], JSON_THROW_ON_ERROR).PHP_EOL;
$kernel->terminate($request, $response);
