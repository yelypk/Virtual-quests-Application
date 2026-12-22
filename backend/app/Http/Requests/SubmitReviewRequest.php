<?php

namespace App\Http\Requests;

use App\Rules\TextInput;
use Illuminate\Foundation\Http\FormRequest;

class SubmitReviewRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'rating' => ['bail', 'required', 'integer:strict', 'between:1,5'],
            'review' => ['bail', 'nullable', new TextInput, 'max:1000'],
        ];
    }
}
