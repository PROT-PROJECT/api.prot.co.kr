<?php

namespace App\Enums;

// 상담 신청 상태. 미응답에서 수락이나 반려로 한 번만 바뀐다 (05 상태 흐름). 되돌리는 화면이 없어 관리자 수정만 바꾼다
final class ConsultationStatus extends Enum
{
    const PENDING = 'PENDING';
    const ACCEPTED = 'ACCEPTED';
    const REJECTED = 'REJECTED';

    public static function getLabel($value)
    {
        $items = [
            self::PENDING => '미응답',
            self::ACCEPTED => '수락',
            self::REJECTED => '반려',
        ];
        return $items[$value] ?? null;
    }
}
