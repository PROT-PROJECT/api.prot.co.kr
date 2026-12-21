<?php

namespace App\Enums;

final class DeviceOs extends Enum
{
    const IOS = 'IOS';
    const ANDROID = 'ANDROID';
    const OTHER = 'OTHER';

    public static function getLabel($value)
    {
        $items = [
            self::IOS => 'iOS',
            self::ANDROID => 'Android',
            self::OTHER => '기타',
        ];
        return $items[$value] ?? null;
    }
}
