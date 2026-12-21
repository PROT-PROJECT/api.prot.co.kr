<?php

namespace App\Enums;

final class LessonRecordStatus extends Enum
{
    const UNCONFIRMED = 'UNCONFIRMED';
    const UNWRITTEN = 'UNWRITTEN';
    const DRAFTED = 'DRAFTED';

    public static function getLabel($value)
    {
        $items = [
            self::UNCONFIRMED => '진행 확인 필요',
            self::UNWRITTEN => '일지 미작성',
            self::DRAFTED => '임시저장',
        ];
        return $items[$value] ?? null;
    }
}
