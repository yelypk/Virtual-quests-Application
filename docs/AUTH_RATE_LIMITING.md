# Security 7.3.2 — Authentication rate limiting

## Server-side limits

| Scope | Budget | Window | Reset |
| --- | ---: | ---: | --- |
| Login endpoint per source IP | 10 requests | 60 s | Cache TTL only |
| Registration endpoint per source IP | 5 requests | 60 s | Cache TTL only |
| Login by normalized email + source IP | 5 credential checks | 60 s | Successful login for this pair, or TTL |
| Login by normalized email across source IPs | 10 credential checks | 300 s | Successful login for this account, or TTL |

These are starting values; tune using operational observations and load tests. The IP
limit is applied by named Laravel route middleware before Form Request validation, so
invalid request bodies consume the same IP budget. Login and registration have separate
names and independent budgets. A successful login must not replenish the IP request
budget. The account/pair budgets are reserved after validation but before password
verification, and retained after failures. RateLimiter increments are checked again
after reservation to reduce concurrent overshoot with a shared atomic cache store.
Blocked credential checks do not reset the window. Other pairs for the same account
retain their own counters. Only the successful pair and account-wide counter are reset.

Every limit returns HTTP 429 with a generic JSON message, a numeric `Retry-After`
header and `retry_after` in the body. If multiple layers are exhausted, the first
rejected layer may only know its own remaining delay. Unknown email addresses and
existing accounts use identical failure and throttle bodies; response timing has
not been certified equal. The client displays the server delay, but no browser-side
counter is trusted as a security control.

## Storage and deployment

The existing database cache migration suffices. `CACHE_LIMITER` can select a dedicated
store; by default it uses `CACHE_STORE` (database in this project's environment).
For multiple application instances use one persistent shared cache with atomic
increments, e.g. Redis or a shared database. Do not use the array store or a
per-process cache for production throttles. Use the same APP_KEY across instances
and do not log credentials or dump cache keys: account identifiers are keyed hashes
rather than raw email addresses. Changing APP_KEY invalidates the existing limiter keys.

Source IP is obtained via Laravel's request API. The current app does not trust
arbitrary X-Forwarded-For headers. If a proxy is added in deployment, explicitly
configure only the actual trusted proxies and their correct forwarded-header
handling. Otherwise many clients can appear under one proxy IP or untrusted client
headers could bypass the intended limit.

## Residual risks

This is a fixed-window mitigation, not a complete anti-bot or denial-of-service system.
A targeted attacker can temporarily exhaust an account budget, but there is no permanent
account lock or username-based response distinction. Shared NATs can exhaust a common
IP budget, and attackers can change source addresses. Parallel-request races, including
successful logins resetting in-flight counters and exact IP middleware limits, have not
been tested in a production Redis/PostgreSQL environment. MFA, adaptive challenges,
security event monitoring, and edge/global load limits are later defense layers.

## Verification

```bash
php artisan test
CACHE_LIMITER=database php artisan test --filter=AuthenticationRateLimitTest
```

The tests simulate source IP changes, malformed inputs, email case changes, untrusted
forwarded headers, cooldown expiry, counter clearing, independent registration budgets,
and the same error bodies for known and unknown accounts. They exercise SQLite with
both the array cache and the database cache; they do not establish production capacity.

References: [Laravel rate limiting](https://laravel.com/docs/12.x/rate-limiting),
[OWASP authentication](https://cheatsheetseries.owasp.org/cheatsheets/Authentication_Cheat_Sheet.html).
