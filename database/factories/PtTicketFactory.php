<?php

namespace Database\Factories;

use App\Enums\PtProductType;
use App\Models\CenterUser;
use App\Models\PtTicket;
use App\Models\Trainer;

class PtTicketFactory extends BaseFactory
{
    protected $model = PtTicket::class;

    public function definition(): array
    {
        return [
            'center_user_id' => CenterUser::factory(),
            'center_id' => fn (array $attributes) => CenterUser::withTrashed()->find($attributes['center_user_id'])->center_id,
            'trainer_id' => Trainer::factory(),
            'pt_product_id' => null,
            'name' => 'PT 10회',
            'type' => PtProductType::NORMAL,
            'lesson_count' => 10,
            'lesson_minutes' => 60,
            'price' => 600000,
            'started_on' => today()->toDateString(),
            'expired_on' => today()->addMonths(6)->toDateString(),
        ];
    }

    public function expired(): static
    {
        return $this->state([
            'started_on' => today()->subMonths(6)->toDateString(),
            'expired_on' => today()->subDay()->toDateString(),
        ]);
    }

    public function notStarted(): static
    {
        return $this->state([
            'started_on' => today()->addDay()->toDateString(),
            'expired_on' => today()->addMonths(6)->toDateString(),
        ]);
    }

    public function expiringInDays(int $days): static
    {
        return $this->state([
            'started_on' => today()->subMonth()->toDateString(),
            'expired_on' => today()->addDays($days)->toDateString(),
        ]);
    }

    public function refunded(): static
    {
        return $this->state(['refunded_at' => now()]);
    }
}
