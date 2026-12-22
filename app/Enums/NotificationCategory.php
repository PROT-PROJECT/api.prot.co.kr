<?php

namespace App\Enums;

// 알림 화면 분류 칩. 칩 "전체" 는 값이 아니라 category 를 보내지 않는 것이다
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
