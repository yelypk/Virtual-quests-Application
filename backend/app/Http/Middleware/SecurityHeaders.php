<?php

namespace App\Http\Middleware;

use App\Security\ResponseHeaders;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        return ResponseHeaders::apply($next($request));
    }
}
