<?php

namespace App\Enums;

final class UserStatus extends Enum
{
    const ACTIVE = 'ACTIVE';
    const EXPIRING = 'EXPIRING';
    const EXPIRED = 'EXPIRED';
    const DORMANT = 'DORMANT';
    const NEW = 'NEW';

    public static function getLabel($value)
    {
        $items = [
            self::ACTIVE => '이용중',
            self::EXPIRING => '만료 임박',
            self::EXPIRED => '만료',
            self::DORMANT => '휴면',
            self::NEW => '신규',
        ];
        return $items[$value] ?? null;
    }

    // 대표 화면(회원 관리)이 쓰는 상태. 대표 회원 관리 탭에는 신규가 없다 (정해야할것 11-B). 상수로 두면 getValues 가 배열까지 값으로 읽어 함수로 둔다
    public static function getOwnerValues(): array
    {
        return [self::ACTIVE, self::EXPIRING, self::EXPIRED, self::DORMANT];
    }

    // 트레이너 화면(트레이너앱 회원 목록, 대표 웹 트레이너의 회원 리스트)이 쓰는 상태. 트레이너 칩과 뱃지에는 휴면이 없다
    public static function getTrainerValues(): array
    {
        return [self::ACTIVE, self::EXPIRING, self::EXPIRED, self::NEW];
    }
}
