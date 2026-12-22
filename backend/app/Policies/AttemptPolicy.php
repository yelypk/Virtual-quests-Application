<?php

namespace App\Policies;

use App\Models\Attempt;
use App\Models\User;

final class AttemptPolicy
{
    public function viewAny(User $user): bool
    {
        // The history endpoint must also scope the collection to $user->attempts().
        return true;
    }

    public function view(User $user, Attempt $attempt): bool
    {
        return $this->owns($user, $attempt);
    }

    public function answer(User $user, Attempt $attempt): bool
    {
        return $this->owns($user, $attempt);
    }

    public function finish(User $user, Attempt $attempt): bool
    {
        return $this->owns($user, $attempt);
    }

    public function review(User $user, Attempt $attempt): bool
    {
        return $this->owns($user, $attempt);
    }

    public function viewSolution(User $user, Attempt $attempt): bool
    {
        return $this->owns($user, $attempt) && $attempt->finished_at !== null;
    }

    private function owns(User $user, Attempt $attempt): bool
    {
        return $attempt->user_id === $user->getKey();
    }
}
