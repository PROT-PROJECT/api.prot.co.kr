<?php

namespace App\Enums;

final class ConversationType extends Enum
{
    const USER_TRAINER = 'USER_TRAINER';
    const OWNER_USER = 'OWNER_USER';
    const OWNER_TRAINER = 'OWNER_TRAINER';

    public static function getLabel($value)
    {
        $items = [
            self::USER_TRAINER => '회원과 트레이너',
            self::OWNER_USER => '대표와 회원',
            self::OWNER_TRAINER => '대표와 트레이너',
        ];
        return $items[$value] ?? null;
    }

    public static function forUser(): array
    {
        return [self::USER_TRAINER, self::OWNER_USER];
    }

    public static function forTrainer(): array
    {
        return [self::USER_TRAINER, self::OWNER_TRAINER];
    }

    public static function forOwner(): array
    {
        return [self::OWNER_USER, self::OWNER_TRAINER];
    }
}
