<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

abstract class CredentialsRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $email = $this->input('email');

        // Do not coerce malformed input (such as an array) into a string.
        if (is_string($email) && mb_check_encoding($email, 'UTF-8')) {
            $this->merge(['email' => mb_strtolower($email)]);
        }
    }
}
