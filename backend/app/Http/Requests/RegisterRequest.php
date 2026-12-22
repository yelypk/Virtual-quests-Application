<?php

namespace App\Http\Requests;

use App\Rules\BcryptPassword;
use App\Rules\TextInput;

class RegisterRequest extends CredentialsRequest
{
    public function rules(): array
    {
        return [
            'name' => ['bail', 'required', new TextInput, 'min:3', 'max:50'],
            'email' => ['bail', 'required', new TextInput, 'email', 'max:254', 'unique:users'],
            'password' => ['bail', 'required', new TextInput, 'min:8', new BcryptPassword],
        ];
    }
}
