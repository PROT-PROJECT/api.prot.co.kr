<?php

namespace App\Enums;

final class XpReason extends Enum
{
    const CHECK_IN = 'CHECK_IN';
    const STREAK_TWO_WEEKS = 'STREAK_TWO_WEEKS';
    const STREAK_FOUR_WEEKS = 'STREAK_FOUR_WEEKS';
    const MIGRATION = 'MIGRATION';

    public static function getLabel($value)
    {
        $items = [
            self::CHECK_IN => '출석',
            self::STREAK_TWO_WEEKS => '2주 연속 달성 보너스',
            self::STREAK_FOUR_WEEKS => '4주 연속 달성 보너스',
            self::MIGRATION => '기존 경험치',
        ];
        return $items[$value] ?? null;
    }
}
