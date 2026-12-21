<?php

namespace App\Enums;

final class RoutineDifficulty extends Enum
{
    const BEGINNER = 'BEGINNER';
    const NOVICE = 'NOVICE';
    const INTERMEDIATE = 'INTERMEDIATE';
    const ADVANCED = 'ADVANCED';

    public static function getLabel($value)
    {
        $items = [
            self::BEGINNER => '입문',
            self::NOVICE => '초급',
            self::INTERMEDIATE => '중급',
            self::ADVANCED => '상급',
        ];
        return $items[$value] ?? null;
    }
}
