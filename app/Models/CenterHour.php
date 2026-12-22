<?php

namespace App\Models;

use App\Enums\Weekday;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Support\Collection;

class CenterHour extends BaseModel
{
    use HasFactory;

    protected $guarded = ['id'];

    protected $casts = [
    ];

    // 대표 웹 요일별 시간의 처음 값 (프론트 components/owner/ownerHours.js initialOwnerHours). 운영 시간과 상담 시간이 같이 쓴다
    const DEFAULT_HOURS = [
        ['day' => Weekday::MON, 'start_time' => '06:00', 'end_time' => '23:00', 'is_closed' => 0],
        ['day' => Weekday::TUE, 'start_time' => '06:00', 'end_time' => '23:00', 'is_closed' => 0],
        ['day' => Weekday::WED, 'start_time' => '06:00', 'end_time' => '23:00', 'is_closed' => 0],
        ['day' => Weekday::THU, 'start_time' => '06:00', 'end_time' => '23:00', 'is_closed' => 0],
        ['day' => Weekday::FRI, 'start_time' => '06:00', 'end_time' => '23:00', 'is_closed' => 0],
        ['day' => Weekday::SAT, 'start_time' => '08:00', 'end_time' => '20:00', 'is_closed' => 0],
        ['day' => Weekday::SUN, 'start_time' => '09:00', 'end_time' => '18:00', 'is_closed' => 0],
        ['day' => Weekday::HOLIDAY, 'start_time' => '09:00', 'end_time' => '18:00', 'is_closed' => 1],
    ];

    // MON ~ SUN, HOLIDAY 순서. FIELD() 는 MySQL 전용이라 PHP 에서 정렬한다
    public static function sortByWeekday(Collection $hours): Collection
    {
        $weekdays = Weekday::getValues();

        return $hours->sortBy(fn (CenterHour $hour) => array_search($hour->day, $weekdays, true))->values();
    }

    public function center()
    {
        return $this->belongsTo(Center::class);
    }
}
