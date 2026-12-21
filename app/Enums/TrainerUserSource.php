<?php

namespace App\Enums;

final class TrainerUserSource extends Enum
{
    const CODE = 'CODE';
    const TICKET = 'TICKET';

    public static function getLabel($value)
    {
        $items = [
            self::CODE => '트레이너 코드',
            self::TICKET => 'PT 이용권',
        ];
        return $items[$value] ?? null;
    }
}
