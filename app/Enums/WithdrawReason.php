<?php

namespace App\Enums;

final class WithdrawReason extends Enum
{
    const UNSUPPORTED_GYM = 'UNSUPPORTED_GYM';
    const PRICE = 'PRICE';
    const APP_ERROR = 'APP_ERROR';
    const SLOW_ANSWER = 'SLOW_ANSWER';
    const PAYMENT = 'PAYMENT';
    const ETC = 'ETC';

    public static function getLabel($value)
    {
        $items = [
            self::UNSUPPORTED_GYM => '제 주변 헬스장에서 지원하지 않아요',
            self::PRICE => 'PT 가격이 달라요',
            self::APP_ERROR => '앱 오류가 많아요',
            self::SLOW_ANSWER => '문의/답변이 너무 오래 걸려요',
            self::PAYMENT => '결제가 불편해요',
            self::ETC => '기타',
        ];
        return $items[$value] ?? null;
    }
}
