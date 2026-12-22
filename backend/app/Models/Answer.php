<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Answer extends Model
{
    protected $fillable = ['task_id', 'value', 'is_correct'];

    protected $hidden = ['is_correct'];

    protected function casts(): array
    {
        return ['value' => 'json', 'is_correct' => 'boolean'];
    }
}
