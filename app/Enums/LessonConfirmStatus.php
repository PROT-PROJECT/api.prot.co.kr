<?php

namespace App\Enums;

// 회원의 수업 확인. 빈 값은 확인을 요청하지 않은 수업이다
final class LessonConfirmStatus extends Enum
{
    const PENDING = 'PENDING';
    const CONFIRMED = 'CONFIRMED';
    const DISPUTED = 'DISPUTED';
    const AUTO_CONFIRMED = 'AUTO_CONFIRMED';

    public static function getLabel($value)
    {
        $items = [
            self::PENDING => '확인 대기',
            self::CONFIRMED => '회원 확인',
            self::DISPUTED => '확인 보류',
            self::AUTO_CONFIRMED => '자동 완료',
        ];
        return $items[$value] ?? null;
    }
}
