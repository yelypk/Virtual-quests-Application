<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class PaginationRequest extends FormRequest
{
    public function rules(): array
    {
        return ['page' => ['bail', 'sometimes', 'integer', 'between:1,10000']];
    }
}
