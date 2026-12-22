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

    // 비교 값 대비 증감률(%, 소수 첫째 자리 반올림). 비교 값이 0 이면 null 이다 (10 결제 숫자 카드 MoM, 03 대시보드 KPI)
    public static function getChangeRate(int $current, int $previous): ?float
    {
        if ($previous === 0) {
            return null;
        }

        return round(($current - $previous) / $previous * 100, 1);
    }

    // 공급가액 (부가세를 뺀 금액)
    public static function getSupplyAmount(int $price): int
    {
        return $price - self::getTaxAmount($price);
    }

    // 부가세가 들어간 금액의 부가세. 토스페이먼츠 결제의 부가세(vat)처럼 11로 나눠 소수 첫째 자리에서 반올림한다
    public static function getTaxAmount(int $price): int
    {
        return (int)round($price / 11);
    }

    // 공급가액에 더할 부가세 (공급가액의 10%). 센터 이용요금처럼 부가세 별도로 정한 금액에 쓴다
    public static function getTaxOfSupply(int $supplyAmount): int
    {
        return (int)round($supplyAmount / 10);
    }
}