<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        api: __DIR__.'/../routes/api.php',
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->trustProxies(at: '*');
        $middleware->append(\App\Http\Middleware\PublicRootUrl::class);

        $middleware->alias([
            'auth.jwt' => \App\Http\Middleware\AuthenticateWithJwt::class,
            'throttle.developer' => \App\Http\Middleware\ThrottleDeveloperApi::class,
            'admin' => \App\Http\Middleware\RequireAdmin::class,
            'admin.ip' => \App\Http\Middleware\AdminIpAllowlist::class,
            'internal' => \App\Http\Middleware\RequireInternal::class,
            'edit.history' => \App\Http\Middleware\RecordsEditHistory::class,
        ]);

        $middleware->validateCsrfTokens(except: [
            'api/*',
            'broadcasting/auth',
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        \Sentry\Laravel\Integration::handles($exceptions);

        $exceptions->render(function (\Illuminate\Validation\ValidationException $exception, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }

            // Logged because a 422 is invisible otherwise: nginx access logs
            // rotate on every deploy, and a customer reporting "The given data
            // was invalid" carries no field, no route and no workspace. The
            // failing keys and rule messages are recorded; request VALUES are
            // not, since they carry prompts and other customer content.
            \Illuminate\Support\Facades\Log::warning('Validation failed', [
                'route'        => $request->path(),
                'method'       => $request->method(),
                'workspace_id' => $request->user()?->workspace_id,
                'user_id'      => $request->user()?->getKey(),
                'fields'       => $exception->errors(),
            ]);

            return response()->json([
                'error' => [
                    'code' => 'validation_error',
                    'message' => 'The given data was invalid.',
                    'details' => $exception->errors(),
                ],
            ], 422);
        });

        // Ensure all API errors return JSON, never HTML
        $exceptions->render(function (\Throwable $e, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }

            $status = match (true) {
                $e instanceof \Illuminate\Auth\AuthenticationException      => 401,
                $e instanceof \Illuminate\Auth\Access\AuthorizationException => 403,
                $e instanceof \Symfony\Component\HttpKernel\Exception\NotFoundHttpException => 404,
                $e instanceof \Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException => 405,
                $e instanceof \Symfony\Component\HttpKernel\Exception\HttpException => $e->getStatusCode(),
                default => 500,
            };

            // The Create worker acts on deliberate server-side messages (for example "nothing was sent"),
            // so its internal routes see them; crashes stay masked everywhere.
            $deliberate = $e instanceof \Symfony\Component\HttpKernel\Exception\HttpException && $e->getMessage() !== ''
                // A vendor hold tells the user to retry shortly, naming no vendor (VendorAlerts): shown, not masked.
                && ($request->is('api/internal/create/*') || isset($e->getHeaders()[\App\Services\Vendors\VendorAlerts::HELD_HEADER]));
            $message = $status < 500 || $deliberate
                ? $e->getMessage() ?: 'An error occurred.'
                : 'An unexpected error occurred. Please try again.';

            // The code names what happened (an assistant read "server_error" for a template that does not exist, 2026-10-16).
            $code = match (true) {
                $status === 400 => 'bad_request', $status === 401 => 'unauthenticated', $status === 402 => 'insufficient_credits',
                $status === 403 => 'forbidden', $status === 404 => 'not_found', $status === 405 => 'method_not_allowed',
                $status === 409 => 'conflict', $status === 422 => 'invalid_request', $status === 429 => 'rate_limited',
                $status === 503 => 'unavailable', default => 'server_error',
            };

            return response()->json([
                'error' => ['code' => $code, 'message' => $message],
            ], $status);
        });
    })->create();
