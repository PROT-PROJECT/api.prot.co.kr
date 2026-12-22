<?php

namespace App\Enums;

/*
 * 센터 구독(CenterSubscription) 상태. 센터가 프로티에 내는 월 이용요금의 결제 상태다 (고객 답 12-14, 설계서 17 이용요금.md).
 * 결제 없이 이용하는 센터(is_exempt)는 이 값과 상관없이 이용한다. 이용할 수 있는지는 CenterSubscription::isUsable 이 정한다
 */
final class SubscriptionStatus extends Enum
{
    const PENDING = 'PENDING';
    const ACTIVE = 'ACTIVE';
    const PAST_DUE = 'PAST_DUE';
    const CANCEL_RESERVED = 'CANCEL_RESERVED';
    const ENDED = 'ENDED';

    public static function getLabel($value)
    {
        $items = [
            self::PENDING => '도입 대기',
            self::ACTIVE => '이용 중',
            self::PAST_DUE => '결제 실패',
            self::CANCEL_RESERVED => '해지 예정',
            self::ENDED => '이용 종료',
        ];
        return $items[$value] ?? null;
    }
}
