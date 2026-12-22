<?php

namespace App\Security;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

final class AuthenticatedSession
{
    public const STARTED_AT = 'auth.authenticated_at';

    public static function begin(Request $request): void
    {
        // Destroy the previous identifier and rotate the CSRF token.
        $request->session()->regenerate(true);
        $request->session()->put(self::STARTED_AT, now()->timestamp);
    }

    public static function expired(Request $request): bool
    {
        $startedAt = $request->session()->get(self::STARTED_AT);
        $now = now()->timestamp;
        $lifetime = (int) config('session.absolute_lifetime', 720) * 60;

        // Pre-upgrade or malformed sessions must authenticate again.
        return ! is_int($startedAt) || $startedAt <= 0 || $startedAt > $now
            || $now - $startedAt >= $lifetime;
    }

    public static function end(Request $request): void
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
    }
}
