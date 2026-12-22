<?php

namespace App\Services;

use App\Models\Quest;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class QuestService
{
    public function create(User $owner, array $data): Quest
    {
        $paths = [];
        try {
            return DB::transaction(function () use ($owner, $data, &$paths) {
                $quest = Quest::create([
                    'owner_id' => $owner->id,
                    'title' => $data['title'],
                    'description' => $data['description'],
                    'time_limit_seconds' => $data['time_limit_seconds'],
                ]);
                foreach ($data['tasks'] as $index => $task) {
                    $file = $task['media'] ?? null;
                    $path = $file ? $file->store('quest-media', 'local') : null;
                    if ($file && ! $path) {
                        throw new RuntimeException('Unable to save media.');
                    }
                    if ($path) {
                        $paths[] = $path;
                    }
                    $type = $task['answer_type'];
                    $solution = $type === 'image_point'
                        ? array_map('floatval', array_intersect_key($task['solution'], array_flip(['x1', 'y1', 'x2', 'y2'])))
                        : ['value' => $type === 'boolean'
                            ? filter_var($task['solution']['value'], FILTER_VALIDATE_BOOLEAN)
                            : $task['solution']['value']];
                    $quest->tasks()->create([
                        'position' => $index + 1,
                        'title' => $task['title'],
                        'question' => $task['question'],
                        'answer_type' => $type,
                        'options' => $type === 'choice' ? $task['options'] : null,
                        'solution' => $solution,
                        'media_path' => $path,
                        'media_type' => $file?->getMimeType(),
                    ]);
                }

                return $quest->loadCount('tasks')->load('owner');
            });
        } catch (Throwable $error) {
            Storage::disk('local')->delete($paths);
            throw $error;
        }
    }
}
