<?php

namespace App\Enums;

final class PaymentStatus extends Enum
{
    const PAID = 'PAID';
    const REFUNDED = 'REFUNDED';

    public static function getLabel($value)
    {
        $items = [
            self::PAID => '완료',
            self::REFUNDED => '환불',
        ];
        return $items[$value] ?? null;
    }
}
