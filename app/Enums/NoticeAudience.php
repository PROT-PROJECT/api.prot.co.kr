<?php

namespace App\Enums;

final class NoticeAudience extends Enum
{
    const ALL = 'ALL';
    const PT = 'PT';
    const MEMBERSHIP = 'MEMBERSHIP';
    const TRAINER = 'TRAINER';

    public static function getLabel($value)
    {
        $items = [
            self::ALL => '전체 회원',
            self::PT => 'PT 회원만',
            self::MEMBERSHIP => '정기권 회원만',
            self::TRAINER => '트레이너',
        ];
        return $items[$value] ?? null;
    }

    public static function getUserValues(): array
    {
        return [self::ALL, self::PT, self::MEMBERSHIP];
    }
}
