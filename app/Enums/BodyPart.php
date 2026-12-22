<?php

namespace App\Enums;

// 부위 (Routine.body_part, Exercise.part). 회원 일지 작성 대상 부위 칩과 운동추가 부위 칩이 보여 줄 값은 프론트가 고른다
final class BodyPart extends Enum
{
    const LOWER = 'LOWER';
    const UPPER = 'UPPER';
    const CHEST = 'CHEST';
    const BACK = 'BACK';
    const SHOULDER = 'SHOULDER';
    const CORE = 'CORE';
    const FULL_BODY = 'FULL_BODY';
    const CARDIO = 'CARDIO';

    public static function getLabel($value)
    {
        $items = [
            self::LOWER => '하체',
            self::UPPER => '상체',
            self::CHEST => '가슴',
            self::BACK => '등',
            self::SHOULDER => '어깨',
            self::CORE => '코어',
            self::FULL_BODY => '전신',
            self::CARDIO => '유산소',
        ];
        return $items[$value] ?? null;
    }
}
