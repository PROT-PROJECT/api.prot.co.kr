<?php

namespace App\Enums;

/*
 * 게시 상태 (13 상태 흐름). 저장하지 않고 published_at, ended_on 과 지금 시각으로 계산한다 (Notice::getStatus, 상태 스코프).
 * 회원앱, 트레이너앱에는 게시중 글만 보인다 (정해야할것 13-B)
 */
final class NoticeStatus extends Enum
{
    const PUBLISHED = 'PUBLISHED';
    const SCHEDULED = 'SCHEDULED';
    const ENDED = 'ENDED';
    const DRAFT = 'DRAFT';

    public static function getLabel($value)
    {
        $items = [
            self::PUBLISHED => '게시중',
            self::SCHEDULED => '예약',
            self::ENDED => '종료',
            self::DRAFT => '임시저장',
        ];
        return $items[$value] ?? null;
    }

    // 작성, 수정 요청에서 고르는 게시 상태 (작성 화면 게시 상태 선택지 세 개). 종료는 기간 끝(ended_on)이 정한다
    public static function getWritableValues(): array
    {
        return [self::PUBLISHED, self::SCHEDULED, self::DRAFT];
    }
}
