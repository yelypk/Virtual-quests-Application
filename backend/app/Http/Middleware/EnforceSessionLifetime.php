<?php

namespace App\Http\Middleware;

use App\Security\AuthenticatedSession;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class EnforceSessionLifetime
{
    public function handle(Request $request, Closure $next): Response
    {
        if (AuthenticatedSession::expired($request)) {
            AuthenticatedSession::end($request);

            return response()->json(['message' => 'Unauthenticated.'], 401, [
                'Cache-Control' => 'private, no-store',
            ]);
        }

        return $next($request);
    }
}
