<?php

namespace App\Enums;

// 소식 분류 (13). 소식 탭, 대표 분류 칩과 분류 탭, 알림 칩 문구다. 행과 상세 뱃지의 짧은 문구 "공지" 는 프론트 뱃지 문구다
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
