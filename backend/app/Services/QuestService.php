<?php

namespace App\Services;

use App\Models\Quest;
use App\Models\User;
use App\Security\PrivateMedia;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

class QuestService
{
    public function __construct(private readonly PrivateMedia $media) {}

    public function create(User $owner, array $data): Quest
    {
        // Prepare at most one video before opening the database transaction or
        // holding the author's row lock; only a successful normalized result is stored.
        $videos = [];
        foreach ($data['tasks'] as $index => $task) {
            $file = $task['media'] ?? null;
            if ($file && $this->media->isVideo($file)) {
                if (count($videos) >= (int) config('media.videos_per_quest')) {
                    throw ValidationException::withMessages(['tasks' => 'Only one video per quest is allowed.']);
                }
                $videos[$index] = $file;
            }
        }
        $normalized = [];
        if ($videos !== []) {
            // Advisory early quota check; the authoritative check is still under row lock.
            $budget = min((int) config('media.quest_bytes'), $this->media->questBudget($owner));
            foreach ($videos as $index => $file) {
                if ($this->media->inputBytes($file) > $budget) {
                    throw ValidationException::withMessages(["tasks.$index.media" => 'Media storage quota exceeded.']);
                }
                $normalized[$index] = $this->media->normalizeVideo($file, "tasks.$index.media");
            }
        }

        $paths = [];
        try {
            return DB::transaction(function () use ($owner, $data, $normalized, &$paths) {
                // Serialize quota accounting and publication across the author's sessions.
                $owner = User::query()->lockForUpdate()->findOrFail($owner->getKey());
                $remaining = min((int) config('media.quest_bytes'), $this->media->questBudget($owner));
                $quest = $owner->quests()->create([
                    'title' => $data['title'],
                    'description' => $data['description'],
                    'time_limit_seconds' => $data['time_limit_seconds'],
                ]);
                foreach ($data['tasks'] as $index => $task) {
                    $file = $task['media'] ?? null;
                    $stored = $file ? $this->media->store($file, 'quest-media', "tasks.$index.media", $remaining, $normalized[$index] ?? null) : null;
                    if ($stored) {
                        $paths[] = $stored['path'];
                        $remaining -= $stored['bytes'];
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
                        'media_path' => $stored['path'] ?? null,
                        'media_type' => $stored['type'] ?? null,
                    ]);
                }

                return $quest->loadCount('tasks')->load('owner');
            });
        } catch (Throwable $error) {
            foreach ($paths as $path) {
                $this->media->remove($path, 'quest-media');
            }
            throw $error;
        }
    }
}
