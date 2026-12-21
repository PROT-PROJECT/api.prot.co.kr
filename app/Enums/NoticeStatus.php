<?php

namespace App\Enums;

final class NoticeStatus extends Enum
{
    const PUBLISHED = 'PUBLISHED';
    const SCHEDULED = 'SCHEDULED';
    const ENDED = 'ENDED';
    const DRAFT = 'DRAFT';

    public static function getLabel($value)
    {
        $items = [
            self::PUBLISHED => '게시중',
            self::SCHEDULED => '예약',
            self::ENDED => '종료',
            self::DRAFT => '임시저장',
        ];
        return $items[$value] ?? null;
    }

    public static function getWritableValues(): array
    {
        return [self::PUBLISHED, self::SCHEDULED, self::DRAFT];
    }
}
