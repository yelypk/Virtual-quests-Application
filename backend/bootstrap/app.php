<?php

use App\Http\Middleware\LimitMediaRequestSize;
use App\Http\Middleware\RestrictApiFetchSite;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\ValidateSpaCsrfToken;
use App\Security\ResponseHeaders;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend([SecurityHeaders::class, LimitMediaRequestSize::class, RestrictApiFetchSite::class]);
        $middleware->web(replace: [ValidateCsrfToken::class => ValidateSpaCsrfToken::class]);
        $middleware->redirectGuestsTo('/auth');
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->render(function (LockTimeoutException $error, Request $request) {
            if ($request->is('api/*')) {
                return response()->json(['message' => 'Session busy. Try again shortly.'], 503, [
                    'Retry-After' => '1',
                    'Cache-Control' => 'private, no-store',
                ]);
            }
        });
        // Authentication/throttle/CSRF errors can be rendered before route middleware.
        $exceptions->respond(function (Response $response, Throwable $error, Request $request) {
            if ($request->is('api/*')) {
                if ($response->getStatusCode() === 419) {
                    $response = response()->json(['message' => 'CSRF token mismatch. Request a new token and try again.'], 419);
                }
                $response->headers->set('Cache-Control', 'private, no-store');
            }

            return ResponseHeaders::apply($response);
        });
        $exceptions->shouldRenderJsonWhen(fn ($request, $error) => $request->is('api/*') || $request->expectsJson());
    })->create();
