<?php

namespace App\Enums;

final class WorkoutType extends Enum
{
    const LOWER = 'LOWER';
    const UPPER = 'UPPER';
    const SHOULDER = 'SHOULDER';
    const CARDIO = 'CARDIO';
    const CORE = 'CORE';
    const STRETCHING = 'STRETCHING';

    public static function getLabel($value)
    {
        $items = [
            self::LOWER => '하체',
            self::UPPER => '상체',
            self::SHOULDER => '어깨',
            self::CARDIO => '유산소',
            self::CORE => '코어',
            self::STRETCHING => '스트레칭',
        ];
        return $items[$value] ?? null;
    }
}
