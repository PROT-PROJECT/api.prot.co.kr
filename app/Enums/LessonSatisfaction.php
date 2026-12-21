<?php

namespace App\Enums;

final class LessonSatisfaction extends Enum
{
    const LIKE = 'LIKE';
    const DISLIKE = 'DISLIKE';

    public static function getLabel($value)
    {
        $items = [
            self::LIKE => '좋아요',
            self::DISLIKE => '아쉬워요',
        ];
        return $items[$value] ?? null;
    }
}
