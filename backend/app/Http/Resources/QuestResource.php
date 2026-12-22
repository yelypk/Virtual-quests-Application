<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class QuestResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'description' => $this->description,
            'time_limit_seconds' => $this->time_limit_seconds,
            'task_count' => $this->tasks_count ?? $this->tasks()->count(),
            'rating' => $this->attempts_avg_rating !== null ? round((float) $this->attempts_avg_rating, 1) : null,
            'author' => $this->owner->name,
            'created_at' => $this->created_at->toISOString(),
        ];
    }
}
