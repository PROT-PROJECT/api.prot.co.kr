<?php

namespace App\Enums;

final class SubscriptionEndReason extends Enum
{
    const CANCELED = 'CANCELED';
    const PAYMENT_FAILED = 'PAYMENT_FAILED';

    public static function getLabel($value)
    {
        $items = [
            self::CANCELED => '해지',
            self::PAYMENT_FAILED => '결제 실패',
        ];
        return $items[$value] ?? null;
    }
}
