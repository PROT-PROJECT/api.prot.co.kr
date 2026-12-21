<?php

namespace App\Enums;

final class SubscriptionPaymentStatus extends Enum
{
    const CONFIRMING = 'CONFIRMING';
    const PAID = 'PAID';
    const FAILED = 'FAILED';
    const REFUNDED = 'REFUNDED';

    public static function getLabel($value)
    {
        $items = [
            self::CONFIRMING => '결제 확인 중',
            self::PAID => '결제 완료',
            self::FAILED => '결제 실패',
            self::REFUNDED => '환불',
        ];
        return $items[$value] ?? null;
    }
}
