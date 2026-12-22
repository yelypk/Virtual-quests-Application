<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Attempt extends Model
{
    protected $fillable = ['user_id', 'quest_id', 'started_at', 'expires_at', 'finished_at', 'score', 'rating', 'review'];

    protected function casts(): array
    {
        return ['user_id' => 'integer', 'started_at' => 'immutable_datetime', 'expires_at' => 'immutable_datetime', 'finished_at' => 'immutable_datetime', 'score' => 'float'];
    }

    public function quest(): BelongsTo
    {
        return $this->belongsTo(Quest::class);
    }

    public function answers(): HasMany
    {
        return $this->hasMany(Answer::class);
    }
}
