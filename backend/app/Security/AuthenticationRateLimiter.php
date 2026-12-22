<?php

namespace App\Security;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

final class AuthenticationRateLimiter
{
    public static function loginIpLimit(Request $request): Limit
    {
        return Limit::perMinute(10)
            ->by(self::fingerprint('ip', $request->ip() ?? 'unknown'))
            ->response(fn (Request $request, array $headers) => self::blocked($headers));
    }

    public static function registrationIpLimit(Request $request): Limit
    {
        return Limit::perMinute(5)
            ->by(self::fingerprint('ip', $request->ip() ?? 'unknown'))
            ->response(fn (Request $request, array $headers) => self::blocked($headers));
    }

    /**
     * Reserve a credential check before invoking the password hasher.
     * Keys use the same normalized, validated email as the authentication query.
     */
    public function reserve(string $email, string $ip): void
    {
        $limits = $this->credentialLimits($email, $ip);
        $retryAfter = 0;
        $blocked = false;

        foreach ($limits as [$key, $maximum, $seconds]) {
            if (RateLimiter::tooManyAttempts($key, $maximum)) {
                $blocked = true;
                $retryAfter = max($retryAfter, RateLimiter::availableIn($key));
            }
        }

        if ($blocked) {
            $this->reject($retryAfter);
        }

        foreach ($limits as [$key, $maximum, $seconds]) {
            // Reserve before verification rather than incrementing only after failure.
            // Checking the returned increment also protects against competing requests
            // that passed the initial check, on a shared store with atomic increments.
            if (RateLimiter::hit($key, $seconds) > $maximum) {
                $this->reject(RateLimiter::availableIn($key));
            }
        }
    }

    public function clearAfterSuccess(string $email, string $ip): void
    {
        foreach ($this->credentialLimits($email, $ip) as [$key]) {
            RateLimiter::clear($key);
        }
        // The route's IP request budget is deliberately NOT cleared by a login.
    }

    private function credentialLimits(string $email, string $ip): array
    {
        $account = self::fingerprint('email', $email);
        $source = self::fingerprint('ip', $ip);

        return [
            ["auth:pair:$account:$source", 5, 60],
            ["auth:account:$account", 10, 300],
        ];
    }

    private static function fingerprint(string $kind, string $value): string
    {
        // Keyed identifiers avoid storing raw email addresses or IPs in these keys.
        return hash_hmac('sha256', $kind.':'.$value, (string) config('app.key'));
    }

    private function reject(int $seconds): never
    {
        throw new HttpResponseException(self::blocked(['Retry-After' => $seconds]));
    }

    public static function blocked(array $headers): JsonResponse
    {
        $seconds = max(1, (int) ($headers['Retry-After'] ?? 1));

        return response()->json([
            'message' => 'Too many authentication attempts. Try again later.',
            'retry_after' => $seconds,
        ], 429, array_replace($headers, [
            'Retry-After' => (string) $seconds,
            'Cache-Control' => 'no-store',
        ]));
    }
}
