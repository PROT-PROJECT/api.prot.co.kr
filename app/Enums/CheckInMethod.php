<?php

namespace App\Enums;

// 체크인 방식. 비콘이 있는 센터는 회원앱이 센터 비콘을 감지해서, 비콘이 없는 센터는 센터에 붙인 체크인 QR 코드를 찍어서 입장한다 (사용자 지시 11-30, 12-11)
final class CheckInMethod extends Enum
{
    const BEACON = 'BEACON';
    const QR = 'QR';

    public static function getLabel($value)
    {
        $items = [
            self::BEACON => '비콘',
            self::QR => 'QR',
        ];
        return $items[$value] ?? null;
    }
}
