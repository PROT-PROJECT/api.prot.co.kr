<?php

namespace Database\Factories;

use App\Models\CenterUser;
use App\Models\Membership;

// 기본은 오늘 시작한 3개월 회원권이다 (살아 있는 회원권)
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

    // 기간이 끝난 회원권
    public function expired(): static
    {
        return $this->state([
            'started_on' => today()->subMonths(3)->toDateString(),
            'ended_on' => today()->subDay()->toDateString(),
        ]);
    }

    // 시작 전인 회원권 (재등록분)
    public function notStarted(): static
    {
        return $this->state([
            'started_on' => today()->addDay()->toDateString(),
            'ended_on' => today()->addMonths(3)->toDateString(),
        ]);
    }

    // 오늘부터 이 날 수 뒤에 끝나는 회원권 (만료 임박 확인)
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
