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

    public static function getOwnerValues(): array
    {
        return [self::ACTIVE, self::EXPIRING, self::EXPIRED, self::DORMANT];
    }

    public static function getTrainerValues(): array
    {
        return [self::ACTIVE, self::EXPIRING, self::EXPIRED, self::NEW];
    }
}
