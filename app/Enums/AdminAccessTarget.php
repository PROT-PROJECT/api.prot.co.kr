<?php

namespace App\Enums;

final class AdminAccessTarget extends Enum
{
    const INQUIRY = 'INQUIRY';
    const CONVERSATION = 'CONVERSATION';

    public static function getLabel($value)
    {
        $items = [
            self::INQUIRY => '문의',
            self::CONVERSATION => '대화',
        ];
        return $items[$value] ?? null;
    }
}
