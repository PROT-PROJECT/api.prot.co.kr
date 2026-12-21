<?php

namespace App\Enums;

final class CheckInMethod extends Enum
{
    const BEACON = 'BEACON';
    const QR = 'QR';

    public static function getLabel($value)
    {
        $items = [
            self::BEACON => '비콘',
            self::QR => 'QR',
        ];
        return $items[$value] ?? null;
    }
}
