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

    public function byCode(): static
    {
        return $this->state(['source' => TrainerUserSource::CODE]);
    }
}
