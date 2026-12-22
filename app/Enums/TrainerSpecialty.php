<?php

namespace App\Enums;

// 트레이너 전문분야 (검색필터 전문분야, 트레이너 전체 탐색 분야 칩, 트레이너 카드). 예약 운동 목적(PtPurpose)과 값이 달라 따로 둔다 (정해야할것 06-1)
final class TrainerSpecialty extends Enum
{
    const CROSSFIT = 'CROSSFIT';
    const BODY_PROFILE = 'BODY_PROFILE';
    const DIET = 'DIET';
    const REHAB = 'REHAB';
    const STRETCHING_YOGA = 'STRETCHING_YOGA';

    public static function getLabel($value)
    {
        $items = [
            self::CROSSFIT => '크로스핏',
            self::BODY_PROFILE => '바디프로필',
            self::DIET => '다이어트',
            self::REHAB => '재활',
            self::STRETCHING_YOGA => '스트레칭/요가',
        ];
        return $items[$value] ?? null;
    }
}
