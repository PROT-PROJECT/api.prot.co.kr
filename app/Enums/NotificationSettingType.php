<?php

namespace App\Enums;

// 알림설정 화면 항목. 트레이너앱 MESSAGE 도 화면 문구가 "트레이너 메시지" 라 문구는 하나다
final class NotificationSettingType extends Enum
{
    const PUSH = 'PUSH';
    const NEWS = 'NEWS';
    const PROMOTION = 'PROMOTION';
    const MESSAGE = 'MESSAGE';
    const ATTENDANCE = 'ATTENDANCE';
    const PT_REQUEST_RESULT = 'PT_REQUEST_RESULT';
    const PT_BOOKING = 'PT_BOOKING';

    public static function getLabel($value)
    {
        $items = [
            self::PUSH => '푸시 알림 허용',
            self::NEWS => '소식/공지',
            self::PROMOTION => '프로모션',
            self::MESSAGE => '트레이너 메시지',
            self::ATTENDANCE => '출석 알림',
            self::PT_REQUEST_RESULT => 'PT 신청 결과',
            self::PT_BOOKING => 'PT 예약 알림',
        ];
        return $items[$value] ?? null;
    }

    // 회원앱 알림설정 화면 순서
    public static function forUser(): array
    {
        return [self::PUSH, self::NEWS, self::PROMOTION, self::MESSAGE, self::ATTENDANCE, self::PT_REQUEST_RESULT];
    }

    // 트레이너앱 알림설정 화면 순서
    public static function forTrainer(): array
    {
        return [self::PUSH, self::NEWS, self::PROMOTION, self::MESSAGE, self::ATTENDANCE, self::PT_BOOKING];
    }
}
