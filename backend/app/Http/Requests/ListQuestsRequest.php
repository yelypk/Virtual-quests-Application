<?php

namespace App\Http\Requests;

use App\Rules\TextInput;

class ListQuestsRequest extends PaginationRequest
{
    public function rules(): array
    {
        return parent::rules() + [
            'search' => ['bail', 'nullable', new TextInput, 'max:120'],
            'sort' => ['bail', 'nullable', 'string', 'in:rating,rating_asc,newest,title'],
            'mine' => ['nullable', 'boolean'],
        ];
    }
}
