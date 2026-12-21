<?php

namespace App\Enums;

final class RoutineSetType extends Enum
{
    const WARMUP = 'WARMUP';
    const MAIN = 'MAIN';

    public static function getLabel($value)
    {
        $items = [
            self::WARMUP => '준비',
            self::MAIN => '본세트',
        ];
        return $items[$value] ?? null;
    }
}
