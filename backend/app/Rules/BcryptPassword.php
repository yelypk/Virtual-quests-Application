<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class BcryptPassword implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        // bcrypt operates on bytes, not Unicode characters.
        if (! is_string($value) || strlen($value) > 72 || str_contains($value, "\0")) {
            $fail('The :attribute must contain at most 72 bytes and no null bytes.');
        }
    }
}
