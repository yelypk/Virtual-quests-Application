<?php

namespace App\Http\Requests;

use App\Rules\TextInput;
use Illuminate\Foundation\Http\FormRequest;

class UpdateProfileRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'name' => ['bail', 'required', new TextInput, 'min:3', 'max:50'],
            'avatar' => ['bail', 'nullable', 'file', 'mimetypes:image/jpeg,image/png,image/webp', 'max:4096'],
        ];
    }
}
