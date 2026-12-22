<?php

namespace App\Security;

use Symfony\Component\HttpFoundation\Response;

final class ResponseHeaders
{
    // Laravel serves data, private media and health/error responses, not the SPA.
    // Also sandbox direct navigation to those resources.
    public const CSP = "default-src 'none'; base-uri 'none'; frame-ancestors 'none'; form-action 'none'; sandbox";

    public static function apply(Response $response): Response
    {
        foreach ([
            'Content-Security-Policy' => self::CSP,
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'X-XSS-Protection' => '0',
            'Referrer-Policy' => 'no-referrer',
            'Permissions-Policy' => 'camera=(), microphone=(), geolocation=(), payment=()',
            'Cross-Origin-Resource-Policy' => 'same-origin',
        ] as $name => $value) {
            $response->headers->set($name, $value);
        }

        return $response;
    }
}
