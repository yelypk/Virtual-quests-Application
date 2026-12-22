# Security 7.3.4 — CSRF protection for the React SPA

## Protocol

The application uses Laravel's session-bound synchronizer token, not custom crypto.
React obtains a token from the same-origin `GET /api/v1/csrf` endpoint. The response is
not cacheable and the token is held only in memory for the next unsafe request.
The frontend sends it in `X-CSRF-TOKEN` with the session cookie. Laravel's existing
constant-time comparison verifies the token against the server-side session.

All current POST/PUT endpoints (registration, login, logout, profile, quest creation,
attempt start, answers, finish and reviews) remain behind the web group's CSRF check.
The custom middleware only narrows token transport for /api/v1: query parameters,
form-body _token and legacy X-XSRF-TOKEN are not accepted for this API.
Multipart forms also use the required header. Automatic emission of Laravel's
additional XSRF-TOKEN cookie is disabled because the SPA never uses it. A cookie
left by an older version is ignored and expires normally. The session cookie remains
HttpOnly, host-only and Secure outside local/test environments.

The login/registration/logout session rotation from 7.3.3 also renews the CSRF token.
Missing, wrong, other-session or stale tokens produce HTTP 419 and a generic no-store
JSON response. The frontend asks the user to repeat their action after a mismatch;
it fetches a fresh token on the next explicit submission and never automatically
replays a state-changing request.

## Browser origin defense in depth

The SPA and API are same-origin via a reverse proxy (including Vite development).
Known cross-site and same-site cross-origin browser requests to /api/v1 are rejected
with HTTP 403 based on Sec-Fetch-Site before the server starts a session. A missing
or unknown Fetch Metadata header is allowed for compatibility, but never bypasses
token verification. No browser CORS grant is configured, so another website cannot
read a credentialed CSRF response. CORS by itself does not prevent a form submission;
the token check remains mandatory. Do not enable wildcard/credentialed CORS or
exempt API routes from CSRF as a workaround for a separate-origin deployment.
If the deployment later intentionally uses distinct frontend/API origins, revisit the
origin policy, cookie scope, CORS and threat model together.

The client uses relative API URLs, same-origin credentials, no-store fetches and
rejects unexpected redirects; it does not put CSRF tokens in URLs, localStorage or
global headers. HTTPS is necessary in deployment. A valid same-origin XSS can still
read synchronizer tokens and act as that user; XSS defenses and authorization are
independent requirements.

## Verification

```bash
php artisan config:clear
php artisan test --filter=CsrfProtectionTest
php artisan test
cd ../frontend
npm run build
```

Normal Laravel feature tests skip CSRF verification in the testing environment.
The dedicated suite swaps only the test-skip method (runningUnitTests) for a
false-returning override. All other behavior is the actual production middleware.
It exercises database sessions and encrypted cookies; tests prove that rejected
requests leave records and uploaded files unchanged and correct headers permit them.
A real local HTTP smoke check with APP_ENV=local and a disposable SQLite database also
verified 419 for missing/invalid/stale tokens, 403 for cross-site metadata, successful
registration/update/logout with valid tokens, and no extra XSRF-TOKEN cookie.
Those server HTTP checks do not certify a real browser or production proxy deployment.

References: [Laravel CSRF](https://laravel.com/docs/12.x/csrf),
[OWASP CSRF Prevention Cheat Sheet](https://cheatsheetseries.owasp.org/cheatsheets/Cross-Site_Request_Forgery_Prevention_Cheat_Sheet.html).
