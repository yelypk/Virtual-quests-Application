<?php

return [
    // New hashes are always Argon2id. Do not downgrade this driver to bcrypt.
    'driver' => 'argon2id-migrate',

    // OWASP baseline: 19 MiB, two iterations, one thread.
    'argon' => [
        'memory' => (int) env('ARGON_MEMORY', 19456),
        'time' => (int) env('ARGON_TIME', 2),
        'threads' => (int) env('ARGON_THREADS', 1),
        'verify' => true,
    ],

    // Only needed for the previous release's stored hashes and legacy test fixtures.
    'bcrypt' => [
        'rounds' => (int) env('BCRYPT_ROUNDS', 12),
        'verify' => true,
        'limit' => 72,
    ],

    // Set false once no legacy accounts remain (or a password-reset workflow exists).
    'allow_legacy_bcrypt' => filter_var(env('ALLOW_LEGACY_BCRYPT', true), FILTER_VALIDATE_BOOLEAN),

    // Laravel rehashes after successful authentication, not after a failed login.
    'rehash_on_login' => true,
];
