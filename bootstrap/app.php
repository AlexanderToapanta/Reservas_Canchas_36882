<?php

use App\Exceptions\DomainException;
use App\Exceptions\InvalidCredentialsException;
use App\Http\Middleware\AuthenticateJwt;
use App\Http\Middleware\RequireRole;
use App\Http\Middleware\LogRequestContext;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->append(LogRequestContext::class);
        $middleware->alias(['jwt' => AuthenticateJwt::class, 'role' => RequireRole::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->render(function (InvalidCredentialsException $e, Request $request) {
            return response()->json([
                'code' => 'INVALID_CREDENTIALS',
                'message' => $e->getMessage(),
                'request_id' => $request->header('X-Request-Id', (string) Str::uuid()),
            ], 401);
        });

        $exceptions->render(function (DomainException $e, Request $request) {
            return response()->json([
                'code' => $e->errorCode(),
                'message' => $e->getMessage(),
                'request_id' => $request->header('X-Request-Id', (string) Str::uuid()),
            ], $e->statusCode());
        });
    })->create();
