<?php

namespace App\Enums;

final class CouponTarget extends Enum
{
    const ALL = 'ALL';
    const PT = 'PT';
    const PRODUCT = 'PRODUCT';

    public static function getLabel($value)
    {
        $items = [
            self::ALL => '전체 상품',
            self::PT => 'PT 상품',
            self::PRODUCT => '특정 상품',
        ];
        return $items[$value] ?? null;
    }
}
