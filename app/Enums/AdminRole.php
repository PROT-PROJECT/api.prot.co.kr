<?php

namespace App\Enums;

final class AdminRole extends Enum
{
    const SUPER = 'SUPER';
    const GENERAL = 'GENERAL';
    const SETTLEMENT = 'SETTLEMENT';

    public static function getLabel($value)
    {
        $items = [
            self::SUPER => '최고 관리자',
            self::GENERAL => '일반 관리자',
            self::SETTLEMENT => '정산 담당자',
        ];
        return $items[$value] ?? null;
    }
}
