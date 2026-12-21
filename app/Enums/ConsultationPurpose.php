<?php

namespace App\Enums;

final class ConsultationPurpose extends Enum
{
    const MEMBERSHIP = 'MEMBERSHIP';
    const PT = 'PT';

    public static function getLabel($value)
    {
        $items = [
            self::MEMBERSHIP => '회원권 등록',
            self::PT => 'PT 등록',
        ];
        return $items[$value] ?? null;
    }
}
