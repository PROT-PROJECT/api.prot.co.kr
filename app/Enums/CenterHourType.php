<?php

namespace App\Enums;

final class CenterHourType extends Enum
{
    const OPERATION = 'OPERATION';
    const CONSULTATION = 'CONSULTATION';

    public static function getLabel($value)
    {
        $items = [
            self::OPERATION => '운영 시간',
            self::CONSULTATION => '상담 시간',
        ];
        return $items[$value] ?? null;
    }
}
