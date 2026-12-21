<?php

namespace App\Enums;

final class NoticeType extends Enum
{
    const NOTICE = 'NOTICE';
    const EVENT = 'EVENT';

    public static function getLabel($value)
    {
        $items = [
            self::NOTICE => '공지사항',
            self::EVENT => '이벤트',
        ];
        return $items[$value] ?? null;
    }
}
