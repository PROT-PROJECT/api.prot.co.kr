<?php

namespace Database\Factories;

use App\Models\CenterUser;
use App\Models\Membership;

class MembershipFactory extends BaseFactory
{
    protected $model = Membership::class;

    public function definition(): array
    {
        return [
            'center_user_id' => CenterUser::factory(),
            'center_id' => fn (array $attributes) => CenterUser::withTrashed()->find($attributes['center_user_id'])->center_id,
            'membership_product_id' => null,
            'name' => '정기 3개월',
            'months' => 3,
            'price' => 240000,
            'started_on' => today()->toDateString(),
            'ended_on' => today()->addMonths(3)->subDay()->toDateString(),
        ];
    }

    public function expired(): static
    {
        return $this->state([
            'started_on' => today()->subMonths(3)->toDateString(),
            'ended_on' => today()->subDay()->toDateString(),
        ]);
    }

    public function notStarted(): static
    {
        return $this->state([
            'started_on' => today()->addDay()->toDateString(),
            'ended_on' => today()->addMonths(3)->toDateString(),
        ]);
    }

    public function endingInDays(int $days): static
    {
        return $this->state([
            'started_on' => today()->subMonth()->toDateString(),
            'ended_on' => today()->addDays($days)->toDateString(),
        ]);
    }

    public function refunded(): static
    {
        return $this->state(['refunded_at' => now()]);
    }
}
