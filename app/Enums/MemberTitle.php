<?php

namespace App\Enums;

/*
 * 회원 칭호 (Figma 수정본 PROT / 출석 칭호 1005:7437, 칭호 보관함 1030:3289). 누적 경험치로 얻는 칭호 넷과 누적 출석으로 얻는 칭호 셋이다
 * 얻는 기준은 App\Services\MemberGrowth 의 XP_TITLES, ATTENDANCE_TITLES 다. 회원이 고른 대표 칭호는 users.representative_title 에 남는다
 */
final class MemberTitle extends Enum
{
    const STARTER = 'STARTER';
    const HELLINI = 'HELLINI';
    const NOVICE = 'NOVICE';
    const INTERMEDIATE = 'INTERMEDIATE';
    const ADVANCED = 'ADVANCED';
    const MASTER = 'MASTER';
    const HELLCHANG = 'HELLCHANG';

    public static function getLabel($value)
    {
        $items = [
            self::STARTER => '헬스 입문자',
            self::HELLINI => '헬린이',
            self::NOVICE => '헬스 초보자',
            self::INTERMEDIATE => '헬스 중급자',
            self::ADVANCED => '헬스 상급자',
            self::MASTER => '헬스 고수',
            self::HELLCHANG => '헬창',
        ];
        return $items[$value] ?? null;
    }
}
