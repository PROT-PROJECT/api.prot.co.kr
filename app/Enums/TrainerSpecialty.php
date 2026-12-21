<?php

namespace App\Enums;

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
