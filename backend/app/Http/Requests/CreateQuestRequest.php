<?php

namespace App\Http\Requests;

use App\Enums\AnswerType;
use App\Rules\TextInput;
use App\Security\PrivateMedia;
use App\Support\AnswerPayload;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class CreateQuestRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'title' => ['bail', 'required', new TextInput, 'max:120'],
            'description' => ['bail', 'required', new TextInput, 'max:3000'],
            'time_limit_seconds' => ['required', 'integer', 'min:10', 'max:86400'],
            'tasks' => ['required', 'array', 'list', 'min:1', 'max:30'],
            'tasks.*' => ['required', 'array:title,question,answer_type,options,solution,media'],
            'tasks.*.title' => ['bail', 'required', new TextInput, 'max:120'],
            'tasks.*.question' => ['bail', 'required', new TextInput, 'max:2000'],
            'tasks.*.answer_type' => ['bail', 'required', 'string', Rule::enum(AnswerType::class)],
            'tasks.*.options' => ['nullable', 'array', 'list', 'min:2', 'max:6'],
            'tasks.*.options.*' => ['bail', 'required', new TextInput, 'max:250'],
            'tasks.*.solution' => ['required', 'array:value,x1,y1,x2,y2'],
            'tasks.*.solution.value' => ['nullable'],
            'tasks.*.solution.x1' => ['nullable', 'numeric', 'between:0,1'],
            'tasks.*.solution.y1' => ['nullable', 'numeric', 'between:0,1'],
            'tasks.*.solution.x2' => ['nullable', 'numeric', 'between:0,1'],
            'tasks.*.solution.y2' => ['nullable', 'numeric', 'between:0,1'],
            'tasks.*.media' => ['bail', 'nullable', 'file', 'mimetypes:image/jpeg,image/png,image/webp,video/mp4,video/webm', 'max:20480'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            $total = 0;
            $videos = 0;
            foreach ($this->input('tasks', []) as $i => $task) {
                if ($file = $this->file("tasks.$i.media")) {
                    $total += app(PrivateMedia::class)->inputBytes($file);
                    if (app(PrivateMedia::class)->isVideo($file)) {
                        $videos++;
                    }
                }
                $solution = $task['solution'];
                $value = $solution['value'] ?? null;
                $ok = match ($task['answer_type']) {
                    'choice' => count($solution) === 1 && AnswerPayload::isText($value)
                        && count(array_unique($task['options'] ?? [])) === count($task['options'] ?? [])
                        && in_array($value, $task['options'] ?? [], true),
                    'text' => count($solution) === 1 && AnswerPayload::isText($value),
                    'boolean' => count($solution) === 1 && in_array($value, [true, false, 'true', 'false'], true),
                    'image_point' => count($solution) === 4 && isset($solution['x1'], $solution['y1'], $solution['x2'], $solution['y2'])
                        && $solution['x1'] < $solution['x2'] && $solution['y1'] < $solution['y2']
                        && str_starts_with($this->file("tasks.$i.media")?->getMimeType() ?? '', 'image/'),
                    default => false,
                };
                if ($task['answer_type'] !== 'choice' && isset($task['options'])) {
                    $validator->errors()->add("tasks.$i.options", 'Options are only allowed for choice tasks.');
                }
                if (! $ok) {
                    $validator->errors()->add("tasks.$i.solution", 'Invalid solution for the selected answer type.');
                }
            }
            if ($videos > (int) config('media.videos_per_quest')) {
                $validator->errors()->add('tasks', 'Only one video per quest is allowed.');
            }
            if ($total > (int) config('media.quest_bytes')) {
                $validator->errors()->add('tasks', 'Total media size exceeds the quest limit.');
            }
        }];
    }
}
