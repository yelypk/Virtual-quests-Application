<?php

namespace App\Services;

use App\Enums\AnswerType;
use App\Models\Task;
use App\Support\AnswerPayload;
use Illuminate\Validation\ValidationException;

class AnswerChecker
{
    public function check(Task $task, mixed $value): bool
    {
        $solution = $task->solution;

        return match ($task->answer_type) {
            AnswerType::Choice => is_string($value) && in_array($value, $task->options ?? [], true)
                ? $value === $solution['value'] : $this->invalid(),
            AnswerType::Text => AnswerPayload::isText($value)
                ? mb_strtolower(trim($value)) === mb_strtolower(trim($solution['value'])) : $this->invalid(),
            AnswerType::Boolean => is_bool($value) ? $value === $solution['value'] : $this->invalid(),
            AnswerType::ImagePoint => $this->checkPoint($solution, $value),
        };
    }

    private function checkPoint(array $solution, mixed $value): bool
    {
        if (! AnswerPayload::isPoint($value)) {
            $this->invalid();
        }

        return $value['x'] >= $solution['x1'] && $value['x'] <= $solution['x2']
            && $value['y'] >= $solution['y1'] && $value['y'] <= $solution['y2'];
    }

    private function invalid(): never
    {
        throw ValidationException::withMessages(['value' => 'Invalid answer for the selected task.']);
    }
}
