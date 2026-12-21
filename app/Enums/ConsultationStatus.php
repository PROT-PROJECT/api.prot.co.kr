<?php

namespace App\Enums;

final class ConsultationStatus extends Enum
{
    const PENDING = 'PENDING';
    const ACCEPTED = 'ACCEPTED';
    const REJECTED = 'REJECTED';

    public static function getLabel($value)
    {
        $items = [
            self::PENDING => '미응답',
            self::ACCEPTED => '수락',
            self::REJECTED => '반려',
        ];
        return $items[$value] ?? null;
    }
}
