# Security 7.3.3 — Sessions and cookies

## Session lifecycle

Authentication stays on Laravel's server-side session guard, not client-stored JWTs.
Login and registration rotate the session ID with destruction of the old ID, regenerate
the CSRF token and record the authenticated start time. Logout invalidates the current
session and renews the token. Existing authenticated sessions without the new marker
must sign in once again.

The database session driver's idle lifetime defaults to 120 minutes. The application
also enforces a server-side absolute authenticated lifetime of 720 minutes (12 hours),
even when requests keep the session active. Both are configurable in minutes. The
absolute check applies to authenticated API routes; the public CSRF refresh endpoint
ends expired authenticated sessions and returns a fresh anonymous token for login.
An expired session receives 401 on protected endpoints; logging in again does not
delete a user's quests or progress. Lifetime defaults are initial product decisions,
not universal OWASP-prescribed values.

Session payloads are always encrypted by Laravel. User/session metadata (row ID,
user ID, IP, user agent, last activity) remain database metadata, not encrypted by
this setting. Protect the session store and APP_KEY. Do not regenerate APP_KEY just
to deploy this change: it would invalidate encrypted sessions and other encrypted data.

## Cookies

| Setting | Local HTTP / tests | Non-local environments |
| --- | --- | --- |
| Session cookie name | Existing name | __Host- prefix |
| Secure | Configurable; false by default | true, even if old .env says false |
| HttpOnly | true | true |
| SameSite | Lax | Lax |
| Path / Domain | /, host-only | /, host-only |
| Session payload encryption | true | true |

Production requires HTTPS on the browser-facing origin. Do not set APP_ENV=local on
a public host to bypass Secure. The prefix relies on a browser that enforces cookie
prefix rules. Keep the frontend and API same-origin. The readable XSRF-TOKEN cookie
(if emitted by Laravel) is not the session ID and will be reviewed with CSRF in 7.3.4.

Protected API responses and rendered API errors use Cache-Control: private, no-store.
This limits HTTP caching, not what an XSS or privileged browser extension could access.

## Concurrent requests and storage

Laravel session blocking serializes requests carrying the same session ID, including
authentication and logout, to reduce stale-session writes after invalidation. Locks
default to 120 seconds with a 5-second acquisition wait. On lock timeout, return
503 with Retry-After: 1. The cache lock store is shared with CACHE_STORE by default,
or can be configured with SESSION_BLOCK_STORE. The current database/cache migrations
already support session rows and cache locks.

Only database/Redis server-side sessions and a database/Redis lock store are accepted
in non-local environments. Local development may also use the file session driver;
the array session driver is for tests only. Use a shared store across instances.
Tune lock duration against the maximum allowed request duration. These protections
are not a guarantee for requests that run longer than the lock lease, or for arbitrary
multi-worker/Redis/PostgreSQL races. Concurrency/load tests are still necessary.
A copied *currently valid* session cookie could be replayed until invalidation or
expiry; this change does not eliminate the need for TLS, XSS prevention and MFA.

## Verification

```bash
php artisan config:clear
php artisan test
php artisan test --filter=SessionSecurityTest
```

These tests explicitly send the encrypted session cookie between simulated HTTP
requests, clear cached test guards/stores and use actual SQLite session/cache-lock
tables. They cover login/registration rotation, logout and replay, idle/absolute
expiry, missing marker, encrypted payload, cookie attributes, no-store responses,
tampering, and session lock contention. The default Laravel HTTP test suite still
bypasses CSRF checks; real CSRF enforcement and browser behavior are separate steps.

References: [Laravel sessions](https://laravel.com/docs/12.x/session),
[OWASP Session Management Cheat Sheet](https://cheatsheetseries.owasp.org/cheatsheets/Session_Management_Cheat_Sheet.html).
