<?php

namespace App\Enums;

final class AdminAccessPurpose extends Enum
{
    const INQUIRY_REPLY = 'INQUIRY_REPLY';
    const REPORT_ACTION = 'REPORT_ACTION';
    const DISPUTE = 'DISPUTE';

    public static function getLabel($value)
    {
        $items = [
            self::INQUIRY_REPLY => '문의 답변',
            self::REPORT_ACTION => '신고 사실 확인·피해 조치',
            self::DISPUTE => '분쟁 처리',
        ];
        return $items[$value] ?? null;
    }
}
