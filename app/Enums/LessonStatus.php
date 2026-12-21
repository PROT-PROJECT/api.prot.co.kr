<?php

namespace App\Enums;

final class LessonStatus extends Enum
{
    const SCHEDULED = 'SCHEDULED';
    const IN_PROGRESS = 'IN_PROGRESS';
    const COMPLETED = 'COMPLETED';
    const CANCELED = 'CANCELED';

    public static function getLabel($value)
    {
        $items = [
            self::SCHEDULED => '예정',
            self::IN_PROGRESS => '진행 중',
            self::COMPLETED => '완료',
            self::CANCELED => '취소',
        ];
        return $items[$value] ?? null;
    }
}
