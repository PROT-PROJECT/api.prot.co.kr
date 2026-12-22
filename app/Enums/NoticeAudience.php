<?php

namespace App\Enums;

/*
 * 노출 대상 (13, 정해야할것 13-C). 고른 대상만 글을 보고 게시 알림을 받는다.
 * 회원은 ALL, PT(살아 있는 PT 이용권), MEMBERSHIP(살아 있는 회원권) 가운데 하나라도 맞으면 보고, 트레이너는 ALL(전체 회원)이나 TRAINER 를 고른 글을 본다 (사용자 지시 12-22). 게시 알림은 TRAINER 를 고른 글만 간다
 */
final class NoticeAudience extends Enum
{
    const ALL = 'ALL';
    const PT = 'PT';
    const MEMBERSHIP = 'MEMBERSHIP';
    const TRAINER = 'TRAINER';

    public static function getLabel($value)
    {
        $items = [
            self::ALL => '전체 회원',
            self::PT => 'PT 회원만',
            self::MEMBERSHIP => '정기권 회원만',
            self::TRAINER => '트레이너',
        ];
        return $items[$value] ?? null;
    }

    // 트레이너 소식에 보이는 대상. 게시 알림 대상(Notice::getRecipients)과는 다르다
    public static function getTrainerValues(): array
    {
        return [self::ALL, self::TRAINER];
    }

    // 회원이 보는 대상 (트레이너 대상을 뺀 나머지)
    public static function getUserValues(): array
    {
        return [self::ALL, self::PT, self::MEMBERSHIP];
    }
}
