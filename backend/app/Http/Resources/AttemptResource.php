<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AttemptResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $attempt = $this->resource->loadMissing(['quest.tasks', 'answers']);
        $answers = $attempt->answers->keyBy('task_id');
        $finished = $attempt->finished_at !== null;

        return [
            'id' => $attempt->id,
            'quest_id' => $attempt->quest_id,
            'started_at' => $attempt->started_at->toISOString(),
            'expires_at' => $attempt->expires_at->toISOString(),
            'server_time' => now()->toISOString(),
            'finished_at' => $attempt->finished_at?->toISOString(),
            'score' => $attempt->score,
            'rating' => $attempt->rating,
            'review' => $attempt->review,
            'tasks' => $attempt->quest->tasks->map(function ($task) use ($answers, $finished) {
                $answer = $answers->get($task->id);
                $data = [
                    'id' => $task->id,
                    'position' => $task->position,
                    'title' => $task->title,
                    'question' => $task->question,
                    'answer_type' => $task->answer_type->value,
                    'options' => $task->options,
                    'media_type' => $task->media_type,
                    'media_url' => $task->media_path ? "/api/v1/tasks/{$task->id}/media" : null,
                    'answer' => $answer?->value,
                    'answered' => $answer !== null,
                ];
                if ($finished) {
                    $data['is_correct'] = $answer?->is_correct;
                    $data['solution'] = $task->solution;
                }

                return $data;
            }),
        ];
    }
}
