# Security 7.3.1 — Password hashing

## New accounts

The application uses Laravel's Argon2id hasher via a narrowly scoped migration driver.
The default work factor is memory 19,456 KiB (19 MiB), time 2, threads 1, a baseline
from the OWASP Password Storage Cheat Sheet. PHP generates a random salt; no custom
cryptography, manual salt, plaintext password storage, or reversibly encrypted password
is needed. Tune the work factor on the deployment host; do not weaken it.

New passwords must be 15–256 Unicode code points (minimum 15 because MFA is not yet
implemented). Passwords containing null bytes or invalid UTF-8 are rejected.
Login imposes only the maximum length so existing shorter passwords remain usable.
React mirrors these limits without silently truncating passwords.

## Existing bcrypt rows

- New registrations always store Argon2id.
- On login, only Argon2id and (when enabled) bcrypt hashes are accepted.
  Unknown/malformed hashes fail authentication. The bcrypt branch refuses input longer
  than 72 bytes to prevent silent suffix truncation.
- Laravel's rehash-on-login updates the hash only after successful authentication,
  including when Argon2id parameters change. No table migration is required.
- Users who cannot authenticate with the old bcrypt representation need a verified
  password-reset process. This project does not yet have one. Do not silently truncate
  their password or disable algorithm checking globally.
- Old hashes remain in the database until the corresponding accounts log in;
  changing the setting alone does not convert them.

## Deploy and retire compatibility

Verify PHP support before deploying:
```bash
php -r 'echo implode(", ", password_algos()), PHP_EOL;'
```
The list must contain `argon2id`. The application refuses to downgrade if it is missing.
The defaults are in `config/hashing.php`. The existing local .env can be kept; the
optional new settings are documented in .env.example.

Leave `ALLOW_LEGACY_BCRYPT=true` during migration. Monitor how many rows have hashes
other than Argon2id without logging or exporting their contents, for example in a
trusted administrative Tinker session:

```php
App\Models\User::where('password', 'not like', '$argon2id$%')->count();
```

When all accounts have migrated (or a verified recovery workflow exists), set
`ALLOW_LEGACY_BCRYPT=false` and rebuild the configuration cache on deployment.
Do not revert to the previous bcrypt-only application after creating Argon2id rows;
a rollback requires an Argon2id-compatible version, not converting hashes back.

## Verification

Run `php artisan test` and `npm run build`. Feature tests check salt uniqueness,
actual algorithm and parameters, password input boundaries, migration only after
successful login, rejection of bcrypt suffix aliases, rejection of unknown hashes,
work-factor upgrades, and retiring bcrypt compatibility.

SQLite tests do not establish production capacity. Argon2id consumes memory for
each concurrent verification; rate limits and load testing are the next steps.

Sources: [OWASP Password Storage Cheat Sheet](https://cheatsheetseries.owasp.org/cheatsheets/Password_Storage_Cheat_Sheet.html),
[OWASP Authentication Cheat Sheet](https://cheatsheetseries.owasp.org/cheatsheets/Authentication_Cheat_Sheet.html),
[Laravel hashing](https://laravel.com/docs/12.x/hashing).
