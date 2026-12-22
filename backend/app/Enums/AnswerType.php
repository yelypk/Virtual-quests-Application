<?php

namespace App\Enums;

enum AnswerType: string
{
    case Choice = 'choice';
    case Text = 'text';
    case Boolean = 'boolean';
    case ImagePoint = 'image_point';
}
