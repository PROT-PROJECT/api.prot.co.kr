<?php

namespace App\Enums;

// 수업 만족도 응답 (회원앱 수업 만족도 화면의 [좋아요], [아쉬워요]). 좋아요를 고른 회원 수만 트레이너 프로필에 보인다
final class LessonSatisfaction extends Enum
{
    const LIKE = 'LIKE';
    const DISLIKE = 'DISLIKE';

    public static function getLabel($value)
    {
        $items = [
            self::LIKE => '좋아요',
            self::DISLIKE => '아쉬워요',
        ];
        return $items[$value] ?? null;
    }
}
