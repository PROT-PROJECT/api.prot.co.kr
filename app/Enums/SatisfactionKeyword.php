<?php

namespace App\Enums;

final class SatisfactionKeyword extends Enum
{
    const KIND = 'KIND';
    const PROFESSIONAL = 'PROFESSIONAL';
    const CLEAR_EXPLANATION = 'CLEAR_EXPLANATION';
    const POSTURE_CARE = 'POSTURE_CARE';
    const FITS_MY_LEVEL = 'FITS_MY_LEVEL';

    public static function getLabel($value)
    {
        $items = [
            self::KIND => '친절해요',
            self::PROFESSIONAL => '전문성이 느껴져요',
            self::CLEAR_EXPLANATION => '설명이 이해하기 쉬워요',
            self::POSTURE_CARE => '자세를 꼼꼼히 봐줘요',
            self::FITS_MY_LEVEL => '내 수준에 맞춰줘요',
        ];
        return $items[$value] ?? null;
    }
}
