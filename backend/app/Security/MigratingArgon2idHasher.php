<?php

namespace App\Security;

use Illuminate\Hashing\Argon2IdHasher;
use RuntimeException;

final class MigratingArgon2idHasher extends Argon2IdHasher
{
    public function __construct(array $options, private readonly bool $allowLegacyBcrypt)
    {
        if (! in_array('argon2id', password_algos(), true)) {
            throw new RuntimeException('PHP Argon2id support is required; refusing to downgrade password hashing.');
        }

        // Never disable algorithm verification for Argon2id.
        parent::__construct(array_replace($options, ['verify' => true]));
    }

    public function check(#[\SensitiveParameter] $value, $hashedValue, array $options = []): bool
    {
        if (! is_string($value) || ! is_string($hashedValue) || $hashedValue === ''
            || strlen($value) > 1024 || str_contains($value, "\0")) {
            return false;
        }

        // Only accept the current algorithm and the one actually used in the previous release.
        // A bcrypt password must not exceed 72 bytes: PHP would silently ignore its suffix.
        return match ($this->info($hashedValue)['algoName']) {
            'argon2id' => parent::check($value, $hashedValue, $options),
            'bcrypt' => $this->allowLegacyBcrypt && strlen($value) <= 72
                && password_verify($value, $hashedValue),
            default => false,
        };
    }
}
