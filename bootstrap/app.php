<?php

use Illuminate\Foundation\Application;
use Illuminate\Auth\AuthenticationException;
use Symfony\Component\HttpFoundation\Response;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__ . '/../routes/web.php',
        api: __DIR__ . '/../routes/api.php',
        commands: __DIR__ . '/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->alias([
            'broadcast.partner' => \App\Http\Middleware\AuthenticateBroadcastPartner::class,
        ]);

        // No web login page exists: never redirect guests, so an unauthenticated call always
        // reaches the AuthenticationException handler below (JSON 401) instead of a 500.
        $middleware->redirectGuestsTo(fn () => null);
    })
    ->withExceptions(function (Exceptions $exceptions) {

        // Broadcaster API (api/v1/broadcast/*): partners need real HTTP status codes.
        $exceptions->render(function (Throwable $e, $request) {
            if (! $request->is('api/v1/broadcast/*')) {
                return;
            }

            if ($e instanceof \Illuminate\Validation\ValidationException) {
                return response()->json(['message' => 'Validation error', 'errors' => $e->errors()], 422);
            }

            if ($e instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface) {
                return response()->json(['message' => $e->getMessage() ?: 'Error'], $e->getStatusCode(), $e->getHeaders());
            }

            report($e);

            return response()->json(['message' => 'Server error'], 500);
        });

        // Authentication errors: missing / expired / revoked token (e.g. logged in on another device).
        // Always JSON with HTTP 401 for the API, even without an Accept header (otherwise Laravel
        // tries to redirect to a web login route that does not exist and returns a 500).
        $exceptions->render(function (
            AuthenticationException $e,
            $request
        ) {
            if (! $request->expectsJson() && ! $request->is('api/*')) {
                return;
            }

            $hasAuthHeader = $request->headers->has('authorization');

            return response()->json([
                'success' => false,
                'message' => $hasAuthHeader
                    ? 'Invalid or expired access token'
                    : 'Access token is missing',
                'error' => 'unauthenticated',
            ], 401);
        });


        // Validation errors
        $exceptions->render(function (
            \Illuminate\Validation\ValidationException $e,
            $request
        ) {
            if (! $request->expectsJson()) {
                return;
            }

            return response()->json([
                'success' => false,
                'message' => 'Validation error',
                'errors' => $e->errors(),
            ], 200);
        });


        // Model not found (findOrFail)
        $exceptions->render(function (
            \Illuminate\Database\Eloquent\ModelNotFoundException $e,
            $request
        ) {
            if (! $request->expectsJson()) {
                return;
            }

            return response()->json([
                'success' => false,
                'message' => 'Record not found',
            ], 200);
        });


        // Route not found
        $exceptions->render(function (
            \Symfony\Component\HttpKernel\Exception\NotFoundHttpException $e,
            $request
        ) {
            if (! $request->expectsJson()) {
                return;
            }

            return response()->json([
                'success' => false,
                'message' => 'Record not found',
            ], 200);
        });


        // Catch all other exceptions
        $exceptions->render(function (
            Throwable $e,
            $request
        ) {
            if (! $request->expectsJson()) {
                return;
            }

            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 200);
        });


        // API calls WITHOUT "Accept: application/json" (the mobile app sends none). Laravel would
        // answer a validation error with a 302 redirect, and other errors with an HTML page.
        // Answer with JSON instead, keeping a real error status (never 200: the app treats any 200
        // as success). Calls that send the Accept header are handled above and are unchanged.
        $exceptions->render(function (Throwable $e, $request) {
            if ($request->expectsJson() || ! $request->is('api/*')) {
                return;
            }

            if ($e instanceof \Illuminate\Validation\ValidationException) {
                return response()->json([
                    'success' => false,
                    'message' => 'Validation error',
                    'errors' => $e->errors(),
                ], 422);
            }

            if ($e instanceof \Illuminate\Database\Eloquent\ModelNotFoundException) {
                return response()->json(['success' => false, 'message' => 'Record not found'], 404);
            }

            if ($e instanceof \Illuminate\Auth\Access\AuthorizationException) {
                return response()->json(['success' => false, 'message' => $e->getMessage() ?: 'Forbidden'], 403);
            }

            if ($e instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface) {
                return response()->json(
                    ['success' => false, 'message' => $e->getMessage() ?: 'Error'],
                    $e->getStatusCode(),
                    $e->getHeaders()
                );
            }

            return response()->json([
                'success' => false,
                'message' => config('app.debug') ? $e->getMessage() : 'Server error',
            ], 500);
        });
    })->create();
