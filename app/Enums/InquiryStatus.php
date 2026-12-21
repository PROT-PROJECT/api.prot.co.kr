<?php

namespace App\Enums;

final class InquiryStatus extends Enum
{
    const PENDING = 'PENDING';
    const ANSWERED = 'ANSWERED';

    public static function getLabel($value)
    {
        $items = [
            self::PENDING => '미응답',
            self::ANSWERED => '답변완료',
        ];
        return $items[$value] ?? null;
    }
}
