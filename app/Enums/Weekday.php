<?php

namespace App\Enums;

use Carbon\Carbon;
use Illuminate\Support\Str;

final class Weekday extends Enum
{
    const MON = 'MON';
    const TUE = 'TUE';
    const WED = 'WED';
    const THU = 'THU';
    const FRI = 'FRI';
    const SAT = 'SAT';
    const SUN = 'SUN';
    const HOLIDAY = 'HOLIDAY';

    public static function getLabel($value)
    {
        $items = [
            self::MON => '월요일',
            self::TUE => '화요일',
            self::WED => '수요일',
            self::THU => '목요일',
            self::FRI => '금요일',
            self::SAT => '토요일',
            self::SUN => '일요일',
            self::HOLIDAY => '공휴일',
        ];
        return $items[$value] ?? null;
    }

    // 그 날짜의 요일 (MON ~ SUN). 공휴일인지는 보지 않는다 (공휴일 줄은 Holiday::getWeekdayOf)
    public static function of(Carbon $date): string
    {
        return Str::upper($date->shortEnglishDayOfWeek);
    }

    // 공휴일을 뺀 월 ~ 일. 가능시간은 HOLIDAY 를 받지 않는다 (07)
    public static function getDays(): array
    {
        return [self::MON, self::TUE, self::WED, self::THU, self::FRI, self::SAT, self::SUN];
    }

    // 그 날짜가 든 주(월 ~ 일)의 월요일 0시 (07 주간 일정, 트레이너 시간표, 시더)
    public static function getMonday(Carbon $date): Carbon
    {
        return $date->copy()->startOfWeek(Carbon::MONDAY);
    }

    // 그 날짜가 든 주의 그 요일 (MON ~ SUN) 0시
    public static function getDateInWeek(string $day, Carbon $date): Carbon
    {
        return self::getMonday($date)->addDays(array_search($day, self::getDays(), true));
    }
}
