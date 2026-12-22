<?php

namespace App\Policies;

use App\Models\Task;
use App\Models\User;

final class TaskPolicy
{
    public function viewMedia(User $user, Task $task): bool
    {
        // The author or a participant in this exact quest can view its task media.
        // An attempt in a different quest does not grant access.
        return $task->quest()->where('owner_id', $user->getKey())->exists()
            || $user->attempts()->where('quest_id', $task->quest_id)->exists();
    }
}
