<?php

namespace App\Enums;

final class PtProductType extends Enum
{
    const NORMAL = 'NORMAL';
    const TRIAL = 'TRIAL';

    public static function getLabel($value)
    {
        $items = [
            self::NORMAL => '일반',
            self::TRIAL => '무료 체험',
        ];
        return $items[$value] ?? null;
    }
}
