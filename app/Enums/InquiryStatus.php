<?php

namespace App\Enums;

/*
 * 문의 답변 상태 (14 상태 흐름). 저장하지 않고 answered_at 으로 계산한다 (Inquiry::getStatus, 상태 스코프).
 * 문구는 대표 웹 두 곳(대시보드 문의 카드 칩, 문의 패널 칩)의 미응답이다. 회원 문의내역의 확인중 문구는 그 화면에 둔다
 */
final class InquiryStatus extends Enum
{
    const PENDING = 'PENDING';
    const ANSWERED = 'ANSWERED';

    public static function getLabel($value)
    {
        $items = [
            self::PENDING => '미응답',
            self::ANSWERED => '답변완료',
        ];
        return $items[$value] ?? null;
    }
}
