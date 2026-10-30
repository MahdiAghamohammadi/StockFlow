<?php

use App\Http\Middleware\AssignRequestId;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend(AssignRequestId::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api', 'api/*') || $request->expectsJson(),
        );
        $exceptions->report(function (Throwable $exception): ?bool {
            $request = request();
            if (! $request->is('api', 'api/*')) {
                return null;
            }
            // Expected framework 4xx exceptions are already excluded by Laravel.
            // Do not pass the exception, its message, headers or body to logging:
            // database errors and arbitrary exception messages may contain secrets.
            Log::error('Unexpected API exception.', [
                'request_id' => AssignRequestId::id($request),
                'method' => $request->method(),
                'route' => $request->route()?->getName(),
                'path' => $request->route()?->uri() ?? 'api/*',
                'exception_type' => $exception::class,
            ]);

            return false; // Prevent a second, unsafe default exception report.
        });
        $exceptions->respond(function (Response $response, Throwable $exception, Request $request): Response {
            if (! $request->is('api', 'api/*') || $response->getStatusCode() < 400) {
                return $response;
            }
            $status = $response->getStatusCode();
            $data = $response instanceof JsonResponse ? $response->getData(true) : [];
            $message = match (true) {
                $status === 404 => 'Not Found.',
                $status === 503 => 'Service Unavailable.',
                $status >= 500 => 'Server Error.',
                default => $data['message'] ?? Response::$statusTexts[$status] ?? 'Request failed.',
            };
            $body = ['message' => $message, 'request_id' => AssignRequestId::id($request)];
            if ($status === 422 && isset($data['errors'])) {
                $body['errors'] = $data['errors'];
            }
            $headers = $response->headers->all();
            unset($headers['content-length']);
            $headers['X-Request-ID'] = AssignRequestId::id($request);

            return response()->json($body, $status, $headers);
        });
    })->create();
