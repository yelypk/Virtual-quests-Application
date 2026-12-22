<?php

namespace App\Support;

final class AnswerPayload
{
    public static function isText(mixed $value): bool
    {
        return is_string($value) && mb_check_encoding($value, 'UTF-8')
            && ! str_contains($value, "\0") && trim($value) !== '' && mb_strlen($value) <= 1000;
    }

    public static function isPoint(mixed $value): bool
    {
        if (! is_array($value) || count($value) !== 2 || ! isset($value['x'], $value['y'])) {
            return false;
        }

        foreach ([$value['x'], $value['y']] as $coordinate) {
            if ((! is_int($coordinate) && ! is_float($coordinate))
                || ! is_finite((float) $coordinate) || $coordinate < 0 || $coordinate > 1) {
                return false;
            }
        }

        return true;
    }
}
