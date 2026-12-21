<?php

namespace App\Enums;

final class CenterTrainerStatus extends Enum
{
    const ACTIVE = 'ACTIVE';
    const ON_LEAVE = 'ON_LEAVE';
    const RESIGNED = 'RESIGNED';

    public static function getLabel($value)
    {
        $items = [
            self::ACTIVE => '활동중',
            self::ON_LEAVE => '휴직',
            self::RESIGNED => '퇴사',
        ];
        return $items[$value] ?? null;
    }
}
