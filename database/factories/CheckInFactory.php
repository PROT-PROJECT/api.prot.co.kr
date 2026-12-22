<?php

namespace Database\Factories;

use App\Models\CenterUser;
use App\Models\CheckIn;
use Carbon\Carbon;

// 기본은 지금 입장하고 퇴장하지 않은 출석이다. 센터는 명부 행 값을 따르고 입장한 날은 입장 시각의 날짜다
class CheckInFactory extends BaseFactory
{
    protected $model = CheckIn::class;

    public function definition(): array
    {
        return [
            'center_user_id' => CenterUser::factory(),
            'center_id' => fn (array $attributes) => CenterUser::withTrashed()->find($attributes['center_user_id'])->center_id,
            'checked_in_at' => now()->format('Y-m-d H:i:s'),
            'checked_out_at' => null,
            'is_auto_checked_out' => 0,
            'checked_in_on' => fn (array $attributes) => Carbon::parse($attributes['checked_in_at'])->toDateString(),
        ];
    }

    // 입장, 퇴장 시각을 정한 출석. 퇴장 시각이 없으면 퇴장 전이다
    public function at(Carbon $checkedInAt, ?Carbon $checkedOutAt = null): static
    {
        return $this->state([
            'checked_in_at' => $checkedInAt->format('Y-m-d H:i:s'),
            'checked_out_at' => $checkedOutAt?->format('Y-m-d H:i:s'),
            'checked_in_on' => $checkedInAt->toDateString(),
        ]);
    }

    // 입장 6시간 뒤 명령(check-ins:close-open)이 퇴장을 채운 출석. 퇴장 시각은 at() 으로 정한다
    public function autoCheckedOut(): static
    {
        return $this->state(['is_auto_checked_out' => 1]);
    }

    // 며칠 전 19:42 입장, 21:08 퇴장한 출석 (체크인 화면 최근 출석 첫 행)
    public function daysAgo(int $days): static
    {
        $day = today()->subDays($days);

        return $this->at($day->copy()->setTime(19, 42), $day->copy()->setTime(21, 8));
    }
}
