<?php

namespace App\Enums;

final class BodyPart extends Enum
{
    const LOWER = 'LOWER';
    const UPPER = 'UPPER';
    const CHEST = 'CHEST';
    const BACK = 'BACK';
    const SHOULDER = 'SHOULDER';
    const CORE = 'CORE';
    const FULL_BODY = 'FULL_BODY';
    const CARDIO = 'CARDIO';

    public static function getLabel($value)
    {
        $items = [
            self::LOWER => '하체',
            self::UPPER => '상체',
            self::CHEST => '가슴',
            self::BACK => '등',
            self::SHOULDER => '어깨',
            self::CORE => '코어',
            self::FULL_BODY => '전신',
            self::CARDIO => '유산소',
        ];
        return $items[$value] ?? null;
    }
}
