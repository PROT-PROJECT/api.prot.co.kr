<?php


namespace App\Enums;


final class Locale extends Enum
{
    const KO = "ko";

    public static function getDefault(): string
    {
        return self::KO;
    }

    public static function getLabel($value)
    {
        $items = [
            self::KO => '한국어',
        ];
        return $items[$value] ?? null;
    }
}
