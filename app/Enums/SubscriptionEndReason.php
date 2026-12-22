<?php

namespace App\Enums;

// 센터 구독이 끝난 이유 (CenterSubscription.end_reason). 구독이 끝난 센터에만 있다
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
