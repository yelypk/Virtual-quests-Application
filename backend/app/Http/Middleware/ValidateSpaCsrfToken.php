<?php

namespace App\Http\Middleware;

use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;

class ValidateSpaCsrfToken extends ValidateCsrfToken
{
    // The SPA obtains the synchronizer token from /api/v1/csrf.
    // Laravel's additional JavaScript-readable XSRF-TOKEN cookie is unnecessary.
    protected $addHttpCookie = false;

    protected function getTokenFromRequest($request)
    {
        // The SPA always uses this header, including for multipart forms.
        // Do not accept tokens in API request bodies, query strings or legacy cookies.
        if ($request->is('api/v1/*')) {
            return $request->header('X-CSRF-TOKEN');
        }

        return parent::getTokenFromRequest($request);
    }
}
