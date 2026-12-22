<?php

namespace App\Enums;

/*
 * 센터 이용요금 결제(SubscriptionPayment) 상태. 결제를 시도할 때마다 CONFIRMING 으로 남기고 토스페이먼츠 답에 따라 한 번 바뀐다.
 * CONFIRMING 은 토스페이먼츠를 부르는 중이거나 답을 받지 못해 결제됐는지 모르는 결제다 (subscriptions:confirm-payments 가 조회해 끝낸다)
 */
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
