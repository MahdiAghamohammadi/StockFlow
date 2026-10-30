<?php

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;

test('readiness checks PostgreSQL with one read-only query', function (): void {
    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = $query->sql;
    });
    $response = $this->getJson('/api/v1/ready')->assertOk()->assertExactJson(['data' => ['status' => 'ready']]);
    expect($queries)->toBe(['SELECT 1']);
    expect($response->headers->get('X-Request-ID'))->toBeUuid();
});

test('database unavailability returns a redacted correlated 503', function (): void {
    config(['app.debug' => true]);
    DB::shouldReceive('select')->once()->with('SELECT 1')->andThrow(new PDOException('password=secret host=private.internal'));
    $response = $this->getJson('/api/v1/ready')->assertServiceUnavailable()->assertExactJsonStructure(['message', 'request_id'])->assertJsonPath('message', 'Service Unavailable.');
    expect($response->json('request_id'))->toBeUuid()->toBe($response->headers->get('X-Request-ID'));
    expect($response->getContent())->not->toContain('password', 'private.internal', 'secret', 'SQL');
});

test('liveness remains available without checking database or Redis', function (): void {
    DB::shouldReceive('select')->never();
    Redis::shouldReceive('connection')->never();
    $this->getJson('/api/v1/health')->assertOk()->assertExactJson(['data' => ['status' => 'ok']]);
});
