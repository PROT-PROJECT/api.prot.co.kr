<?php

namespace App\Enums;

final class ConversationReportStatus extends Enum
{
    const PENDING = 'PENDING';
    const HANDLED = 'HANDLED';

    public static function getLabel($value)
    {
        $items = [
            self::PENDING => '처리 전',
            self::HANDLED => '처리 완료',
        ];
        return $items[$value] ?? null;
    }
}
