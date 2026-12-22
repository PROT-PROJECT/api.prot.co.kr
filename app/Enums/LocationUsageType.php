<?php

namespace App\Enums;

// 회원, 트레이너의 위치를 쓴 기능 (위치정보 이용 사실 확인자료 LocationUsage)
final class LocationUsageType extends Enum
{
    const NEARBY_CENTERS = 'NEARBY_CENTERS';
    const CENTER_DISTANCES = 'CENTER_DISTANCES';

    public static function getLabel($value)
    {
        $items = [
            self::NEARBY_CENTERS => '내 주변 헬스장 조회',
            self::CENTER_DISTANCES => '헬스장까지의 거리 표시',
        ];
        return $items[$value] ?? null;
    }
}
