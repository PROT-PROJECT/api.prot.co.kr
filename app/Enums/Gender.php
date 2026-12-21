<?php

namespace App\Enums;

final class Gender extends Enum
{
    const MALE = 'MALE';
    const FEMALE = 'FEMALE';

    public static function getLabel($value)
    {
        $items = [
            self::MALE => '남',
            self::FEMALE => '여',
        ];
        return $items[$value] ?? null;
    }
}
