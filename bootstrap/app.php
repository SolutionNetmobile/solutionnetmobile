<?php

use App\Http\Middleware\SecurityHeaders;
use App\Services\Ai\Gateway\GatewayError;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->append(SecurityHeaders::class);

        // Behind a reverse proxy / load balancer (HTTPS termination), trust its forwarded headers.
        $middleware->trustProxies(at: env('TRUSTED_PROXIES'));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Gateway API: an unexpected failure keeps the contract's error format (it is still reported).
        $exceptions->render(function (Throwable $exception, Request $request) {
            if ($request->is('api/v1/ia/*') && ! $exception instanceof HttpExceptionInterface
                && ! $exception instanceof HttpResponseException && ! $exception instanceof ValidationException) {
                return GatewayError::internal()->toResponse();
            }

            return null;
        });

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
