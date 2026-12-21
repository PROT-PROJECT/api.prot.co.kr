<?php

namespace App\Utils;

class MathUtils
{
    public static function getDiscountRate(int $before, int $after): int
    {
        if ($after > $before || $before === 0) {
            return 0;
        }
        if ($after === 0) {
            return 100;
        }

        return (int)round(($before - $after) / $before * 100);
    }

    public static function getChangeRate(int $current, int $previous): ?float
    {
        if ($previous === 0) {
            return null;
        }

        return round(($current - $previous) / $previous * 100, 1);
    }

    public static function getSupplyAmount(int $price): int
    {
        return $price - self::getTaxAmount($price);
    }

    public static function getTaxAmount(int $price): int
    {
        return (int)round($price / 11);
    }

    public static function getTaxOfSupply(int $supplyAmount): int
    {
        return (int)round($supplyAmount / 10);
    }
}