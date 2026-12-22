<?php

namespace App\Enums;

// 상담 신청의 방문 목적. 문구는 대표 분류 탭, 목록, 캘린더 칸이 쓰는 문구다. 'PT 등록' 과 같이 '회원권 등록' 으로 띄어 쓴다 (사용자 지시 11-30)
final class ConsultationPurpose extends Enum
{
    const MEMBERSHIP = 'MEMBERSHIP';
    const PT = 'PT';

    public static function getLabel($value)
    {
        $items = [
            self::MEMBERSHIP => '회원권 등록',
            self::PT => 'PT 등록',
        ];
        return $items[$value] ?? null;
    }
}
