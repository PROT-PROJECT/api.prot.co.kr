<?php

namespace App\Enums;

// PT 예약 신청의 운동 목적. 트레이너 전문분야 칩(06)과 값이 달라 따로 둔다
final class PtPurpose extends Enum
{
    const BASIC_FITNESS = 'BASIC_FITNESS';
    const DIET = 'DIET';
    const BULK_UP = 'BULK_UP';
    const EXERCISE_LEARNING = 'EXERCISE_LEARNING';
    const BODY_PROFILE = 'BODY_PROFILE';
    const REHAB = 'REHAB';

    public static function getLabel($value)
    {
        $items = [
            self::BASIC_FITNESS => '기초 체력',
            self::DIET => '다이어트',
            self::BULK_UP => '벌크업',
            self::EXERCISE_LEARNING => '운동 방법 학습',
            self::BODY_PROFILE => '바디프로필',
            self::REHAB => '재활운동',
        ];
        return $items[$value] ?? null;
    }
}
