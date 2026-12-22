<?php

namespace App\Http\Requests;

use App\Enums\AnswerType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class CreateQuestRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:120'],
            'description' => ['required', 'string', 'max:3000'],
            'time_limit_seconds' => ['required', 'integer', 'min:10', 'max:86400'],
            'tasks' => ['required', 'array', 'list', 'min:1', 'max:30'],
            'tasks.*.title' => ['required', 'string', 'max:120'],
            'tasks.*.question' => ['required', 'string', 'max:2000'],
            'tasks.*.answer_type' => ['required', Rule::enum(AnswerType::class)],
            'tasks.*.options' => ['nullable', 'array', 'list', 'min:2', 'max:6'],
            'tasks.*.options.*' => ['required', 'string', 'max:250'],
            'tasks.*.solution' => ['required', 'array'],
            'tasks.*.solution.value' => ['nullable'],
            'tasks.*.solution.x1' => ['nullable', 'numeric', 'between:0,1'],
            'tasks.*.solution.y1' => ['nullable', 'numeric', 'between:0,1'],
            'tasks.*.solution.x2' => ['nullable', 'numeric', 'between:0,1'],
            'tasks.*.solution.y2' => ['nullable', 'numeric', 'between:0,1'],
            'tasks.*.media' => ['nullable', 'file', 'mimetypes:image/jpeg,image/png,image/webp,video/mp4,video/webm', 'max:20480'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            foreach ($this->input('tasks', []) as $i => $task) {
                $solution = $task['solution'];
                $value = $solution['value'] ?? null;
                $ok = match ($task['answer_type']) {
                    'choice' => is_string($value)
                        && count(array_unique($task['options'] ?? [])) === count($task['options'] ?? [])
                        && in_array($value, $task['options'] ?? [], true),
                    'text' => is_string($value) && trim($value) !== '' && mb_strlen($value) <= 1000,
                    'boolean' => in_array($value, [true, false, 'true', 'false'], true),
                    'image_point' => isset($solution['x1'], $solution['y1'], $solution['x2'], $solution['y2'])
                        && $solution['x1'] < $solution['x2'] && $solution['y1'] < $solution['y2']
                        && str_starts_with($this->file("tasks.$i.media")?->getMimeType() ?? '', 'image/'),
                    default => false,
                };
                if (! $ok) {
                    $validator->errors()->add("tasks.$i.solution", 'Invalid solution for the selected answer type.');
                }
            }
        }];
    }
}
