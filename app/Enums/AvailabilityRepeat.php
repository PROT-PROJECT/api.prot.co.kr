<?php

namespace App\Enums;

// 가능시간 반복
final class AvailabilityRepeat extends Enum
{
    const THIS_WEEK = 'THIS_WEEK';
    const BIWEEKLY = 'BIWEEKLY';
    const WEEKLY = 'WEEKLY';

    public static function getLabel($value)
    {
        $items = [
            self::THIS_WEEK => '이번 주만',
            self::BIWEEKLY => '격주',
            self::WEEKLY => '매주',
        ];
        return $items[$value] ?? null;
    }
}
