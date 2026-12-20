<?php

use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias(['active' => EnsureUserIsActive::class]);
        // Same CSRF protection for the browser session; API-token (Bearer) requests are exempt.
        $middleware->web(replace: [PreventRequestForgery::class => ValidateCsrfToken::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
        // The framework's own messages ("Unauthenticated.", an empty abort(404)...) are in English: show them in Arabic.
        $exceptions->respond(function (Response $response) {
            if (! $response instanceof JsonResponse || ! is_array($data = $response->getData(true)) || ! array_key_exists('message', $data)) {
                return $response;
            }
            $message = (string) $data['message'];
            if ($message === '' || str_starts_with($message, 'The route ') || str_starts_with($message, 'No query results')) {
                $message = Response::$statusTexts[$response->getStatusCode()] ?? 'Server Error';
            }
            $data['message'] = __($message);

            return $response->setData($data);
        });
    })->create();
