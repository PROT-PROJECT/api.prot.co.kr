<?php

namespace App\Enums;

final class PtBookingStatus extends Enum
{
    const PENDING = 'PENDING';
    const ACCEPTED = 'ACCEPTED';
    const REJECTED = 'REJECTED';
    const CANCELED = 'CANCELED';

    public static function getLabel($value)
    {
        $items = [
            self::PENDING => '대기',
            self::ACCEPTED => '승인',
            self::REJECTED => '반려',
            self::CANCELED => '취소',
        ];
        return $items[$value] ?? null;
    }
}
