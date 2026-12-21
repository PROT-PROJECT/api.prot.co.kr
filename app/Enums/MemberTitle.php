<?php

namespace App\Enums;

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
