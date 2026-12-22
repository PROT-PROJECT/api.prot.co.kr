<?php

namespace App\Enums;

// 운동 기록의 운동 부위, 유형 (Figma 수정본 운동 기록 · 부위·유형 선택 860:17030). 운동을 끝낼 때 하나 이상 고른다. 순서는 Figma 목록 순서다
final class WorkoutType extends Enum
{
    const LOWER = 'LOWER';
    const UPPER = 'UPPER';
    const SHOULDER = 'SHOULDER';
    const CARDIO = 'CARDIO';
    const CORE = 'CORE';
    const STRETCHING = 'STRETCHING';

    public static function getLabel($value)
    {
        $items = [
            self::LOWER => '하체',
            self::UPPER => '상체',
            self::SHOULDER => '어깨',
            self::CARDIO => '유산소',
            self::CORE => '코어',
            self::STRETCHING => '스트레칭',
        ];
        return $items[$value] ?? null;
    }
}
