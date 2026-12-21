<?php

namespace App\Enums;

final class NotificationCategory extends Enum
{
    const PT = 'PT';
    const NOTICE = 'NOTICE';
    const EVENT = 'EVENT';

    public static function getLabel($value)
    {
        $items = [
            self::PT => 'PT/예약',
            self::NOTICE => '공지사항',
            self::EVENT => '이벤트',
        ];
        return $items[$value] ?? null;
    }
}
