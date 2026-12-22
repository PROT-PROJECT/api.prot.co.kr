<?php

namespace App\Enums;

// 대화 종류. 대표 쪽은 사람이 아니라 센터로 가리킨다 (12 대화 상대 조합)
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

    // 회원앱 대화 목록에 나오는 종류
    public static function forUser(): array
    {
        return [self::USER_TRAINER, self::OWNER_USER];
    }

    // 트레이너앱 대화 목록에 나오는 종류
    public static function forTrainer(): array
    {
        return [self::USER_TRAINER, self::OWNER_TRAINER];
    }

    // 대표 웹 메시지 패널이 여는 종류
    public static function forOwner(): array
    {
        return [self::OWNER_USER, self::OWNER_TRAINER];
    }
}
