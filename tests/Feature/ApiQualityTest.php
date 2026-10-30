<?php

use App\Models\Category;
use App\Models\Product;
use App\Models\StockBalance;
use App\Models\User;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Log\Logger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Monolog\Handler\TestHandler;
use Monolog\Logger as MonologLogger;

uses(RefreshDatabase::class);

test('API responses generate a new server request ID and ignore client IDs', function (): void {
    $clientId = '11111111-1111-4111-8111-111111111111';
    $first = $this->getJson('/api/v1/health', ['X-Request-ID' => $clientId])->assertOk()->assertExactJson(['data' => ['status' => 'ok']]);
    $second = $this->getJson('/api/v1/health', ['X-Request-ID' => $clientId])->assertOk();
    expect($first->headers->get('X-Request-ID'))->toBeUuid()->not->toBe($clientId);
    expect($second->headers->get('X-Request-ID'))->toBeUuid()->not->toBe($first->headers->get('X-Request-ID'));
});

test('authentication authorization and missing routes return consistent correlated errors', function (): void {
    $this->getJson('/api/v1/users')->assertUnauthorized()->assertExactJsonStructure(['message', 'request_id']);
    $this->administrator();
    $user = User::factory()->create();
    $forbidden = $this->getJson('/api/v1/users', $this->bearerHeaders($user))->assertForbidden()->assertExactJsonStructure(['message', 'request_id']);
    expect($forbidden->json('request_id'))->toBeUuid()->toBe($forbidden->headers->get('X-Request-ID'));
    $missing = $this->get('/api/v1/no-such-route')->assertNotFound()->assertExactJsonStructure(['message', 'request_id'])->assertJsonPath('message', 'Not Found.');
    expect($missing->json('request_id'))->toBeUuid()->toBe($missing->headers->get('X-Request-ID'));
    $this->getJson('/api/v1/products/999999', $this->bearerHeaders($this->administrator()))->assertNotFound()->assertJsonPath('message', 'Not Found.');
});

test('business conflict messages and validation field errors are preserved', function (): void {
    $admin = $this->administrator();
    $category = Category::factory()->create();
    Product::factory()->for($category)->create();
    $conflict = $this->deleteJson('/api/v1/categories/'.$category->id, [], $this->bearerHeaders($admin))->assertConflict()
        ->assertJsonPath('message', 'Cannot delete a category that contains products.')->assertExactJsonStructure(['message', 'request_id']);
    expect($conflict->json('request_id'))->toBe($conflict->headers->get('X-Request-ID'));
    $invalid = $this->postJson('/api/v1/products', [], $this->bearerHeaders($admin))->assertUnprocessable()
        ->assertJsonValidationErrors(['name', 'sku', 'price', 'category_id'])->assertJsonStructure(['message', 'errors', 'request_id']);
    expect($invalid->json('request_id'))->toBeUuid()->toBe($invalid->headers->get('X-Request-ID'));
});

test('rate limiting preserves 429 and Retry-After with the common error shape', function (): void {
    Route::post('api/v1/_test/rate-limit', fn () => response()->json(['data' => 'ok']))->middleware('throttle:1,1')->name('test.rate-limit');
    $this->postJson('/api/v1/_test/rate-limit')->assertOk();
    $response = $this->postJson('/api/v1/_test/rate-limit')->assertTooManyRequests()->assertHeader('Retry-After')->assertExactJsonStructure(['message', 'request_id']);
    expect($response->json('request_id'))->toBeUuid()->toBe($response->headers->get('X-Request-ID'));
    expect((int) $response->headers->get('Retry-After'))->toBeGreaterThan(0);
});

test('unexpected API errors are redacted and reported once with only safe request context', function (bool $debug): void {
    config(['app.debug' => $debug]);
    $logs = apiQualityLogHandler();
    Route::post('api/v1/_test/unexpected/{value}', function (): never {
        throw new RuntimeException('SQL password=exception-secret host=private.internal');
    })->name('test.unexpected');
    $response = $this->postJson('/api/v1/_test/unexpected/private-value?token=query-secret', ['password' => 'body-secret'], [
        'Authorization' => 'Bearer bearer-secret', 'Idempotency-Key' => 'raw-secret-key', 'X-Request-ID' => 'client-secret-id',
    ])->assertInternalServerError()->assertExactJsonStructure(['message', 'request_id'])->assertJsonPath('message', 'Server Error.');
    $records = $logs->getRecords();
    expect($records)->toHaveCount(1);
    expect($records[0]->message)->toBe('Unexpected API exception.');
    expect($records[0]->context)->toBe([
        'request_id' => $response->json('request_id'), 'method' => 'POST', 'route' => 'test.unexpected',
        'path' => 'api/v1/_test/unexpected/{value}', 'exception_type' => RuntimeException::class,
    ]);
    expect($response->json('request_id'))->toBeUuid()->toBe($response->headers->get('X-Request-ID'));
    foreach (['exception-secret', 'private.internal', 'body-secret', 'bearer-secret', 'raw-secret-key', 'client-secret-id', 'query-secret', 'private-value'] as $secret) {
        expect(json_encode($records[0]->context).$records[0]->message.$response->getContent())->not->toContain($secret);
    }
})->with([false, true]);

test('expected API client errors do not produce noisy exception reports', function (): void {
    $logs = apiQualityLogHandler();
    Route::get('api/v1/_test/client-error/{status}', fn (string $status) => abort((int) $status, 'Expected failure.'));
    foreach ([401, 403, 404, 409, 422, 429] as $status) {
        $this->getJson('/api/v1/_test/client-error/'.$status)->assertStatus($status)->assertJsonStructure(['message', 'request_id']);
    }
    expect($logs->getRecords())->toBeEmpty();
});

test('request IDs do not leak between sequential error reports', function (): void {
    $logs = apiQualityLogHandler();
    Route::get('api/v1/_test/unexpected', function (): never {
        throw new RuntimeException('Unexpected.');
    });
    $first = $this->getJson('/api/v1/_test/unexpected')->assertInternalServerError();
    $second = $this->getJson('/api/v1/_test/unexpected')->assertInternalServerError();
    $records = $logs->getRecords();
    expect($records)->toHaveCount(2);
    expect($records[0]->context['request_id'])->toBe($first->json('request_id'));
    expect($records[1]->context['request_id'])->toBe($second->json('request_id'))->not->toBe($first->json('request_id'));
});

test('errors rendered before middleware still receive a server request ID', function (): void {
    $request = Request::create('/api/v1/health');
    $response = app(ExceptionHandler::class)->render($request, new RuntimeException('Never expose this.'));
    $data = json_decode($response->getContent(), true);
    expect($data['message'])->toBe('Server Error.');
    expect($data['request_id'])->toBeUuid()->toBe($response->headers->get('X-Request-ID'));
});

test('idempotent replay preserves JSON and status but uses a new response request ID', function (): void {
    $admin = $this->administrator();
    $balance = StockBalance::factory()->create();
    $payload = ['product_id' => $balance->product_id, 'warehouse_id' => $balance->warehouse_id, 'quantity' => 2];
    $first = $this->postJson('/api/v1/inventory/stock-in', $payload, $this->bearerHeaders($admin) + ['Idempotency-Key' => 'request-id-retry'])->assertCreated();
    $second = $this->postJson('/api/v1/inventory/stock-in', $payload, $this->bearerHeaders($admin) + ['Idempotency-Key' => 'request-id-retry'])->assertCreated()->assertExactJson($first->json());
    expect($first->headers->get('X-Request-ID'))->toBeUuid();
    expect($second->headers->get('X-Request-ID'))->toBeUuid()->not->toBe($first->headers->get('X-Request-ID'));
    $stored = json_decode(DB::table('idempotency_records')->first()->response_payload, true);
    expect($stored)->not->toHaveKey('request_id');
    expect($balance->fresh()->quantity)->toBe(12);
    $this->assertDatabaseCount('stock_movements', 1);
});

function apiQualityLogHandler(): TestHandler
{
    $handler = new TestHandler;
    Log::swap(new Logger(new MonologLogger('api-quality-test', [$handler])));

    return $handler;
}
