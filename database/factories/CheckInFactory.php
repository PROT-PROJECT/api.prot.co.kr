<?php

namespace Database\Factories;

use App\Models\CenterUser;
use App\Models\CheckIn;
use Carbon\Carbon;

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

    public function at(Carbon $checkedInAt, ?Carbon $checkedOutAt = null): static
    {
        return $this->state([
            'checked_in_at' => $checkedInAt->format('Y-m-d H:i:s'),
            'checked_out_at' => $checkedOutAt?->format('Y-m-d H:i:s'),
            'checked_in_on' => $checkedInAt->toDateString(),
        ]);
    }

    public function autoCheckedOut(): static
    {
        return $this->state(['is_auto_checked_out' => 1]);
    }

    public function daysAgo(int $days): static
    {
        $day = today()->subDays($days);

        return $this->at($day->copy()->setTime(19, 42), $day->copy()->setTime(21, 8));
    }
}
