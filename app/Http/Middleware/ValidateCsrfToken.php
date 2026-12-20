<?php

namespace App\Http\Middleware;

use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Request;

/**
 * CSRF protection for the browser session. Requests that carry an `Authorization: Bearer` API token
 * are exempt: a cross-site page cannot set that header without a CORS preflight, and token requests
 * do not rely on cookies.
 */
class ValidateCsrfToken extends PreventRequestForgery
{
    protected function inExceptArray($request): bool
    {
        return $this->usesBearerToken($request) || parent::inExceptArray($request);
    }

    private function usesBearerToken(Request $request): bool
    {
        return $request->bearerToken() !== null && $request->is('api/*');
    }
}
