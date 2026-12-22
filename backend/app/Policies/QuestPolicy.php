<?php

namespace App\Policies;

use App\Models\Quest;
use App\Models\User;

final class QuestPolicy
{
    // All published quests are discoverable and playable by authenticated users.
    // Non-nullable User parameters mean guests are denied by Laravel.
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, Quest $quest): bool
    {
        return true;
    }

    public function create(User $user): bool
    {
        return true;
    }

    public function startAttempt(User $user, Quest $quest): bool
    {
        return true;
    }
}
