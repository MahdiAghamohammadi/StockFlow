<?php

test('health returns only the public liveness status without authentication', function (): void {
    $response = $this->getJson('/api/v1/health');

    $response->assertOk()
        ->assertHeader('Content-Type', 'application/json')
        ->assertExactJson(['data' => ['status' => 'ok']]);
});
