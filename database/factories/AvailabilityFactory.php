<?php

namespace Database\Factories;

use App\Enums\AvailabilityRepeat;
use App\Enums\Weekday;
use App\Models\Availability;
use App\Models\Center;
use App\Models\Trainer;

// 기본은 오늘 또는 오늘 뒤 첫 월요일부터 8주 동안 매주 월요일 08:00 ~ 10:00, 예약 단위 60분이다 (첫 날짜는 등록 API 처럼 정한다)
class AvailabilityFactory extends BaseFactory
{
    protected $model = Availability::class;

    public function definition(): array
    {
        return [
            'trainer_id' => Trainer::factory(),
            'center_id' => Center::factory(),
            'day' => Weekday::MON,
            'start_time' => '08:00',
            'end_time' => '10:00',
            'repeat_type' => AvailabilityRepeat::WEEKLY,
            'slot_minutes' => 60,
            'started_on' => fn (array $attributes) => Availability::getFirstDate($attributes['day'], $attributes['repeat_type'])->toDateString(),
            'ended_on' => fn (array $attributes) => $attributes['repeat_type'] === AvailabilityRepeat::THIS_WEEK
                ? $attributes['started_on']
                : today()->addWeeks(8)->toDateString(),
        ];
    }

    // 그 요일 그 시간
    public function at(string $day, string $startTime, string $endTime): static
    {
        return $this->state([
            'day' => $day,
            'start_time' => $startTime,
            'end_time' => $endTime,
        ]);
    }

    public function thisWeek(): static
    {
        return $this->state(['repeat_type' => AvailabilityRepeat::THIS_WEEK]);
    }

    public function biweekly(): static
    {
        return $this->state(['repeat_type' => AvailabilityRepeat::BIWEEKLY]);
    }
}
