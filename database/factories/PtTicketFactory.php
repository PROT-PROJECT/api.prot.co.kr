<?php

namespace Database\Factories;

use App\Enums\PtProductType;
use App\Models\CenterUser;
use App\Models\PtTicket;
use App\Models\Trainer;

// 기본은 오늘 시작한 10회, 6개월 이용권이다 (수업이 없어 남은 횟수 10, 살아 있는 이용권)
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

    // 만료일이 지난 이용권
    public function expired(): static
    {
        return $this->state([
            'started_on' => today()->subMonths(6)->toDateString(),
            'expired_on' => today()->subDay()->toDateString(),
        ]);
    }

    // 시작 전인 이용권 (재등록분)
    public function notStarted(): static
    {
        return $this->state([
            'started_on' => today()->addDay()->toDateString(),
            'expired_on' => today()->addMonths(6)->toDateString(),
        ]);
    }

    // 오늘부터 이 날 수 뒤에 만료되는 이용권 (만료 임박 확인)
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
