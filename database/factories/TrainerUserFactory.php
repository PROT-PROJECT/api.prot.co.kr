<?php

namespace Database\Factories;

use App\Enums\TrainerUserSource;
use App\Models\CenterUser;
use App\Models\TrainerUser;
use App\Models\Trainer;

class TrainerUserFactory extends BaseFactory
{
    protected $model = TrainerUser::class;

    public function definition(): array
    {
        return [
            'trainer_id' => Trainer::factory(),
            'center_user_id' => CenterUser::factory(),
            'source' => TrainerUserSource::TICKET,
        ];
    }

    // 회원이 트레이너 코드를 넣어 이어진 연결
    public function byCode(): static
    {
        return $this->state(['source' => TrainerUserSource::CODE]);
    }
}
