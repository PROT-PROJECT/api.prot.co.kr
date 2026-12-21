<?php

namespace App\Enums;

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
