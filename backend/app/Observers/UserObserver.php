<?php

namespace App\Observers;

use App\Models\User;
use App\Services\QuestCatalogCache;

final class UserObserver
{
    public function updated(User $user): void
    {
        // Capture the event's changed fields now, then invalidate only on commit.
        // Neither account credentials nor the profile response enter the cache.
        if ($user->wasChanged('name')) {
            $user->getConnection()->afterCommit(
                fn () => app(QuestCatalogCache::class)->invalidate()
            );
        }
    }
}
