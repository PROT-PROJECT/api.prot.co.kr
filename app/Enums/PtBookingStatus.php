<?php

namespace App\Enums;

// PT 예약 신청 상태. 대기에서 승인, 반려, 취소로 한 번만 바뀐다 (07 상태 흐름)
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
