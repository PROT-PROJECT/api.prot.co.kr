<?php

namespace App\Enums;

final class WorkoutStatus extends Enum
{
    const BEFORE = 'BEFORE';
    const IN_PROGRESS = 'IN_PROGRESS';
    const ENDED = 'ENDED';

    public static function getLabel($value)
    {
        $items = [
            self::BEFORE => '운동 전',
            self::IN_PROGRESS => '운동 중',
            self::ENDED => '운동 완료',
        ];
        return $items[$value] ?? null;
    }
}
