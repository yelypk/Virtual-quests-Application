<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class RestrictApiFetchSite
{
    public function handle(Request $request, Closure $next): Response
    {
        // The SPA and API share an origin, including during Vite development.
        // Block known cross-origin browser contexts before starting a session.
        // Missing Fetch Metadata is allowed for older browsers and HTTP clients;
        // it never exempts an unsafe request from the CSRF token check.
        if ($request->is('api/v1/*')
            && in_array($request->header('Sec-Fetch-Site'), ['cross-site', 'same-site'], true)) {
            return response()->json(['message' => 'Cross-origin API requests are not allowed.'], 403, [
                'Cache-Control' => 'private, no-store',
            ]);
        }

        return $next($request);
    }
}
