<?php

namespace App\Enums;

final class PointReason extends Enum
{
    const CHECK_IN = 'CHECK_IN';
    const STREAK_TWO_WEEKS = 'STREAK_TWO_WEEKS';
    const STREAK_FOUR_WEEKS = 'STREAK_FOUR_WEEKS';
    const COUPON_EXCHANGE = 'COUPON_EXCHANGE';
    const COUPON_REFUND = 'COUPON_REFUND';
    const EXPIRE = 'EXPIRE';
    const ADJUST = 'ADJUST';

    public static function getLabel($value)
    {
        $items = [
            self::CHECK_IN => '센터 체크인',
            self::STREAK_TWO_WEEKS => '2주 연속 출석 보너스',
            self::STREAK_FOUR_WEEKS => '4주 연속 출석 보너스',
            self::COUPON_EXCHANGE => '쿠폰 교환',
            self::COUPON_REFUND => '쿠폰 회수 반환',
            self::EXPIRE => '소멸',
            self::ADJUST => '직원 조정',
        ];
        return $items[$value] ?? null;
    }
}
