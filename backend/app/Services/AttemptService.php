<?php

namespace App\Services;

use App\Models\Attempt;
use App\Models\Quest;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class AttemptService
{
    public function __construct(private AnswerChecker $checker) {}

    public function start(User $user, Quest $quest): Attempt
    {
        abort_unless($quest->tasks()->exists(), 422, 'This quest has no tasks.');
        $now = now();
        $attempt = Attempt::firstOrCreate(['user_id' => $user->id, 'quest_id' => $quest->id], [
            'started_at' => $now, 'expires_at' => $now->copy()->addSeconds($quest->time_limit_seconds),
        ]);

        return $this->status($attempt);
    }

    public function status(Attempt $attempt): Attempt
    {
        return DB::transaction(function () use ($attempt) {
            $locked = Attempt::query()->lockForUpdate()->findOrFail($attempt->id);
            if (! $locked->finished_at && now()->greaterThanOrEqualTo($locked->expires_at)) {
                $this->complete($locked, $locked->expires_at);
            }

            return $locked;
        });
    }

    public function answer(Attempt $attempt, int $taskId, mixed $value): Attempt
    {
        return DB::transaction(function () use ($attempt, $taskId, $value) {
            $locked = Attempt::query()->lockForUpdate()->findOrFail($attempt->id);
            abort_if($locked->finished_at || now()->greaterThanOrEqualTo($locked->expires_at), 409, 'Attempt is closed.');
            $task = $locked->quest->tasks()->findOrFail($taskId);
            $correct = $this->checker->check($task, $value);
            $locked->answers()->updateOrCreate(['task_id' => $task->id], ['value' => $value, 'is_correct' => $correct]);

            return $locked;
        });
    }

    public function finish(Attempt $attempt): Attempt
    {
        return DB::transaction(function () use ($attempt) {
            $locked = Attempt::query()->lockForUpdate()->findOrFail($attempt->id);
            if (! $locked->finished_at) {
                $this->complete($locked, now()->min($locked->expires_at));
            }

            return $locked;
        });
    }

    private function complete(Attempt $attempt, $finishedAt): void
    {
        $answers = $attempt->answers()->get();
        $correct = $answers->where('is_correct', true)->count();
        $wrong = $answers->where('is_correct', false)->count();
        $count = $attempt->quest->tasks()->count();
        $attempt->update([
            'score' => round(max(0, $correct - $wrong) / max(1, $count) * 10, 2),
            'finished_at' => $finishedAt,
        ]);
    }
}
