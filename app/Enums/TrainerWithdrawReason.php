<?php

namespace App\Enums;

final class TrainerWithdrawReason extends Enum
{
    const RARELY_USED = 'RARELY_USED';
    const INCONVENIENT = 'INCONVENIENT';
    const MISSING_FEATURE = 'MISSING_FEATURE';
    const PRIVACY = 'PRIVACY';
    const ETC = 'ETC';

    public static function getLabel($value)
    {
        $items = [
            self::RARELY_USED => '이용 빈도가 줄었어요',
            self::INCONVENIENT => '서비스가 불편해요',
            self::MISSING_FEATURE => '필요한 기능이 부족해요',
            self::PRIVACY => '개인정보가 걱정돼요',
            self::ETC => '기타',
        ];
        return $items[$value] ?? null;
    }
}
