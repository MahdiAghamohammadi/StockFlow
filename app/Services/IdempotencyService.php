<?php

namespace App\Services;

use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;
use Spatie\Permission\PermissionRegistrar;

class IdempotencyService
{
    /** @param Closure(): JsonResponse $operation */
    public function execute(FormRequest $request, Closure $operation): JsonResponse
    {
        $key = $request->header('Idempotency-Key');
        if ($key === null) {
            return $operation();
        }
        if (count($request->headers->all('Idempotency-Key')) !== 1 || ! preg_match('/\A[A-Za-z0-9._:-]{8,128}\z/', $key)) {
            throw ValidationException::withMessages(['Idempotency-Key' => 'Use 8–128 ASCII letters, digits, periods, underscores, colons or hyphens.']);
        }
        $scope = [
            'user_id' => $request->user()->id,
            'operation' => $request->route()->getName(),
            // Raw keys never enter SQL bindings or application logs.
            'key' => hash('sha256', $key),
        ];
        $fingerprint = hash('sha256', json_encode($this->canonicalize($request->validated()), JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($request, $operation, $scope, $fingerprint): JsonResponse {
            // ON CONFLICT waits for an uncommitted competing claim. A rollback
            // lets this insert succeed; a commit makes it return zero.
            $claimed = DB::table('idempotency_records')->insertOrIgnore($scope + [
                'request_hash' => $fingerprint,
                'status_code' => null,
                'response_payload' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $record = DB::table('idempotency_records')->where($scope)->lockForUpdate()->first();

            // Initial Form Request authorization may predate a lock wait. Reload
            // both the actor and request-local permission mappings before replay.
            $actor = $request->user()->fresh();
            if (! $actor?->is_active) {
                throw new AuthenticationException;
            }
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            $request->setUserResolver(fn () => $actor);
            if (! $request->authorize()) {
                throw new AuthorizationException;
            }
            abort_unless(hash_equals($record->request_hash, $fingerprint), 409, 'The idempotency key was already used with a different payload.');
            if (! $claimed) {
                if ($record->status_code === null || $record->response_payload === null) {
                    throw new LogicException('An incomplete idempotency record was committed.');
                }

                return new JsonResponse($record->response_payload, $record->status_code, json: true);
            }

            // Materialize Resources inside this transaction. Serialization and
            // record persistence must succeed before business writes can commit.
            $response = $operation();
            if (! $response->isSuccessful()) {
                throw new LogicException('Idempotent operations must return successful JSON responses.');
            }
            DB::table('idempotency_records')->where('id', $record->id)->update([
                'status_code' => $response->getStatusCode(),
                'response_payload' => $response->getContent(),
                'updated_at' => now(),
            ]);

            return $response;
        });
    }

    /** @param array<mixed> $payload
     * @return array<mixed>
     */
    private function canonicalize(array $payload): array
    {
        foreach ($payload as $field => $value) {
            // These four endpoints validate IDs as integers but accept numeric
            // strings. Quantities already require actual PHP integers.
            $payload[$field] = is_array($value) ? $this->canonicalize($value)
                : (str_ends_with((string) $field, '_id') ? (int) $value : $value);
        }
        if (! array_is_list($payload)) {
            ksort($payload, SORT_STRING);
        }

        return $payload;
    }
}
