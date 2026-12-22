<?php

namespace App\Http\Requests;

use App\Rules\BcryptPassword;
use App\Rules\TextInput;

class LoginRequest extends CredentialsRequest
{
    public function rules(): array
    {
        return [
            'email' => ['bail', 'required', new TextInput, 'email', 'max:254'],
            'password' => ['bail', 'required', new TextInput, new BcryptPassword],
        ];
    }
}
