<?php

namespace App\Models;

use App\Enums\AnswerType;
use Illuminate\Database\Eloquent\Model;

class Task extends Model
{
    protected $fillable = ['position', 'title', 'question', 'answer_type', 'options', 'solution', 'media_path', 'media_type'];

    protected $hidden = ['solution', 'media_path'];

    protected function casts(): array
    {
        return ['answer_type' => AnswerType::class, 'options' => 'array', 'solution' => 'array'];
    }
}
