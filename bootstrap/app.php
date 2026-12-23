<?php

use App\Http\Middleware\JwtAuthenticate;
use App\Http\Middleware\RateLimitAction;
use App\Http\Middleware\RateLimitAuth;
use App\Http\Middleware\RequireAdmin;
use App\Http\Middleware\RequireRegistered;
use App\Support\ApiException;
use App\Support\Messages;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        api: __DIR__.'/../routes/api.php',
        apiPrefix: '',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->alias([
            'jwt.auth' => JwtAuthenticate::class,
            'registered.only' => RequireRegistered::class,
            'admin.only' => RequireAdmin::class,
            'rate.auth' => RateLimitAuth::class,
            'rate.action' => RateLimitAction::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->shouldRenderJsonWhen(fn (Request $request, Throwable $e) => true);

        $exceptions->render(function (ApiException $e, Request $request) {
            $lang = Messages::langOf($request);
            return response()->json(
                Messages::errorBody($e->getMessage(), $e->status, $lang),
                $e->status
            );
        });

        $exceptions->render(function (ValidationException $e, Request $request) {
            $lang = Messages::langOf($request);
            $first = collect($e->errors())->flatten()->first() ?: 'invalid input';
            return response()->json(
                Messages::errorBody($first, 400, $lang),
                400
            );
        });

        $exceptions->render(function (NotFoundHttpException $e, Request $request) {
            $lang = Messages::langOf($request);
            return response()->json(
                Messages::errorBody('route not found', 404, $lang),
                404
            );
        });

        $exceptions->render(function (TooManyRequestsHttpException $e, Request $request) {
            $lang = Messages::langOf($request);
            return response()->json(
                Messages::errorBody('too many attempts, try later', 429, $lang),
                429
            );
        });

        $exceptions->render(function (Throwable $e, Request $request) {
            $lang = Messages::langOf($request);
            $status = $e instanceof HttpExceptionInterface ? $e->getStatusCode() : 500;
            $message = $status === 500 ? 'server error' : ($e->getMessage() ?: 'server error');
            return response()->json(
                Messages::errorBody($message, $status, $lang),
                $status
            );
        });
    })->create();
