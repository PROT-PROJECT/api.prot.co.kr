<?php

namespace App\Enums;

final class UserCouponStatus extends Enum
{
    const AVAILABLE = 'AVAILABLE';
    const USED = 'USED';
    const EXPIRED = 'EXPIRED';
    const REVOKED = 'REVOKED';

    public static function getLabel($value)
    {
        $items = [
            self::AVAILABLE => '사용 가능',
            self::USED => '사용 완료',
            self::EXPIRED => '만료',
            self::REVOKED => '회수',
        ];
        return $items[$value] ?? null;
    }
}
