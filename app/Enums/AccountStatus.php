<?php

namespace App\Enums;

final class AccountStatus extends Enum
{
    const ACTIVE = 'ACTIVE';
    const SUSPENDED = 'SUSPENDED';
    const WITHDRAWN = 'WITHDRAWN';

    public static function getLabel($value)
    {
        $items = [
            self::ACTIVE => '활동 중',
            self::SUSPENDED => '정지',
            self::WITHDRAWN => '탈퇴',
        ];
        return $items[$value] ?? null;
    }
}
