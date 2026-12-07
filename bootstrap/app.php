<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        api: __DIR__.'/../routes/api.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend(\App\Http\Middleware\NoStorePublicDirectory::class);
        $middleware->prepend(\App\Http\Middleware\StaffNoStore::class);
        $middleware->append(\App\Http\Middleware\RequestId::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontFlash('activation_code');
        $exceptions->report(function (Throwable $error) {
            if (app()->bound('request') && request()->is('api/staff', 'api/staff/*')) {
                Log::warning('staff_portal.request_failed', ['type' => $error::class]);

                return false;
            }
        });
        $exceptions->render(function (Throwable $error, Request $request) {
            if (! $request->is('api/staff', 'api/staff/*')) {
                return null;
            }
            if ($error instanceof \Illuminate\Validation\ValidationException) {
                return response()->json(['message' => 'Invalid input.', 'errors' => $error->errors()], 422, ['Cache-Control' => 'no-store, private']);
            }
            if ($error instanceof HttpExceptionInterface && $error->getStatusCode() < 500) {
                return response()->json(['message' => $error->getMessage() ?: 'Request unavailable.'], $error->getStatusCode(),
                    $error->getHeaders() + ['Cache-Control' => 'no-store, private']);
            }
            $status = $error instanceof HttpExceptionInterface ? $error->getStatusCode() : 500;

            return response()->json(['message' => 'Staff portal temporarily unavailable.'], $status, ['Cache-Control' => 'no-store, private']);
        });
    })->create();
