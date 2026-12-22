<?php

namespace App\Enums;

// 회원 홈 운동 카드 뱃지의 오늘 운동 상태. 운동 기록(Workout)에는 상태 컬럼이 없고 오늘 시작한 운동의 ended_at 으로 정한다 (WorkoutController@today)
final class WorkoutStatus extends Enum
{
    const BEFORE = 'BEFORE';
    const IN_PROGRESS = 'IN_PROGRESS';
    const ENDED = 'ENDED';

    public static function getLabel($value)
    {
        $items = [
            self::BEFORE => '운동 전',
            self::IN_PROGRESS => '운동 중',
            self::ENDED => '운동 완료',
        ];
        return $items[$value] ?? null;
    }
}
