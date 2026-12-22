<?php

namespace App\Http\Resources;

use App\Security\PrivateMedia;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Gate;

class AttemptResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        // Private resource: enforce the same policy even if a future endpoint forgets
        // the route middleware. Do not load sensitive relations before authorization.
        $gate = Gate::forUser($request->user());
        $gate->authorize('view', $this->resource);
        $attempt = $this->resource->loadMissing(['quest.tasks', 'answers']);
        $answers = $attempt->answers->keyBy('task_id');
        $showSolution = $gate->allows('viewSolution', $attempt);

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
            'tasks' => $attempt->quest->tasks->map(function ($task) use ($answers, $showSolution) {
                $answer = $answers->get($task->id);
                $legacyVideo = str_starts_with((string) $task->media_type, 'video/')
                    && ! PrivateMedia::isNormalizedVideoPath($task->media_path);
                $data = [
                    'id' => $task->id,
                    'position' => $task->position,
                    'title' => $task->title,
                    'question' => $task->question,
                    'answer_type' => $task->answer_type->value,
                    'options' => $task->options,
                    'media_type' => $task->media_type,
                    'media_url' => $task->media_path && ! $legacyVideo ? "/api/v1/tasks/{$task->id}/media" : null,
                    'answer' => $answer?->value,
                    'answered' => $answer !== null,
                ];
                if ($showSolution) {
                    $data['is_correct'] = $answer?->is_correct;
                    $data['solution'] = $task->solution;
                }

                return $data;
            }),
        ];
    }
}
