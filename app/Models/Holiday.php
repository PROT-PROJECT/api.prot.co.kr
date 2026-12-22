<?php

namespace App\Models;

use App\Enums\Weekday;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;

// 관공서 공휴일. 매일 새벽 특일 정보 API 로 등록한다 (HolidaySync). 이 날짜에는 요일 줄 대신 CenterHour 의 HOLIDAY 줄을 쓴다
class Holiday extends BaseModel
{
    use HasFactory;

    // name 컬럼 길이
    const NAME_MAX_LENGTH = 20;

    protected $guarded = ['id'];

    protected $casts = [
    ];

    // 그날 쓸 CenterHour 줄의 요일. 공휴일이면 HOLIDAY, 아니면 그 요일(MON ~ SUN)이다 (운영 시간, 상담 시간)
    public static function getWeekdayOf(Carbon $date): string
    {
        if (static::query()->where('date', $date->toDateString())->exists()) {
            return Weekday::HOLIDAY;
        }

        return Weekday::of($date);
    }
}
