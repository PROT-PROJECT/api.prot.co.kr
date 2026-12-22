<?php

namespace Database\Factories;

use App\Models\Trainer;
use App\Models\TrainerBlock;
use App\Models\User;

// 트레이너가 회원을 차단한 행
class TrainerBlockFactory extends BaseFactory
{
    protected $model = TrainerBlock::class;

    public function definition(): array
    {
        return [
            'trainer_id' => Trainer::factory(),
            'user_id' => User::factory(),
        ];
    }
}
