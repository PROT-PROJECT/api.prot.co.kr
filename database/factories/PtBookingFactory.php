<?php

namespace Database\Factories;

use App\Enums\PtBookingStatus;
use App\Enums\PtCancelPolicy;
use App\Models\CenterUser;
use App\Models\PtBooking;
use App\Models\Trainer;
use Carbon\Carbon;

class PtBookingFactory extends BaseFactory
{
    protected $model = PtBooking::class;

    public function definition(): array
    {
        $scheduledStartedAt = today()->addDay()->setTime(10, 0);

        return [
            'center_user_id' => CenterUser::factory(),
            'center_id' => fn (array $attributes) => CenterUser::withTrashed()->find($attributes['center_user_id'])->center_id,
            'trainer_id' => Trainer::factory(),
            'pt_product_id' => null,
            'pt_ticket_id' => null,
            'product_name' => 'PT 1회권',
            'lesson_minutes' => 60,
            'scheduled_started_at' => $scheduledStartedAt->format('Y-m-d H:i:s'),
            'scheduled_ended_at' => fn (array $attributes) => Carbon::parse($attributes['scheduled_started_at'])->addMinutes($attributes['lesson_minutes'])->format('Y-m-d H:i:s'),
            'purposes' => null,
            'description' => null,
            'cancel_policy' => PtCancelPolicy::PREVIOUS_DAY,
            'cancel_hours' => null,
            'status' => PtBookingStatus::PENDING,
        ];
    }

    public function startingAt(Carbon $scheduledStartedAt): static
    {
        return $this->state(['scheduled_started_at' => $scheduledStartedAt->format('Y-m-d H:i:s')]);
    }

    public function accepted(): static
    {
        return $this->state(fn () => ['status' => PtBookingStatus::ACCEPTED, 'responded_at' => now()->format('Y-m-d H:i:s')]);
    }

    public function rejected(): static
    {
        return $this->state(fn () => ['status' => PtBookingStatus::REJECTED, 'responded_at' => now()->format('Y-m-d H:i:s')]);
    }

    public function canceled(): static
    {
        return $this->state(fn () => ['status' => PtBookingStatus::CANCELED, 'canceled_at' => now()->format('Y-m-d H:i:s')]);
    }
}
