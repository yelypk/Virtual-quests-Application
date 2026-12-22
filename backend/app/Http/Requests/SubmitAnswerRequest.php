<?php

namespace App\Http\Requests;

use App\Support\AnswerPayload;
use Closure;

class SubmitAnswerRequest extends OwnedAttemptRequest
{
    public function rules(): array
    {
        return [
            'value' => ['bail', 'required', function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_bool($value) && ! AnswerPayload::isText($value) && ! AnswerPayload::isPoint($value)) {
                    $fail('The :attribute must be text, a boolean, or a point with numeric x and y between 0 and 1.');
                }
            }],
        ];
    }
}
