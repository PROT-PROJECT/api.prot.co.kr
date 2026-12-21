<?php

namespace App\Enums;

final class PaymentMethod extends Enum
{
    const CARD = 'CARD';
    const CASH = 'CASH';
    const TRANSFER = 'TRANSFER';
    const EASY_PAY = 'EASY_PAY';

    public static function getLabel($value)
    {
        $items = [
            self::CARD => '카드',
            self::CASH => '현금',
            self::TRANSFER => '계좌이체',
            self::EASY_PAY => '간편결제',
        ];
        return $items[$value] ?? null;
    }
}
