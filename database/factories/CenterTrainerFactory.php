<?php

namespace Database\Factories;

use App\Enums\CenterTrainerStatus;
use App\Models\Center;
use App\Models\CenterTrainer;
use App\Models\Trainer;

class CenterTrainerFactory extends BaseFactory
{
    protected $model = CenterTrainer::class;

    public function definition(): array
    {
        return [
            'center_id' => Center::factory(),
            'trainer_id' => Trainer::factory(),
            'status' => CenterTrainerStatus::ACTIVE,
            'joined_on' => today()->toDateString(),
        ];
    }

    public function onLeave(): static
    {
        return $this->state(['status' => CenterTrainerStatus::ON_LEAVE]);
    }

    public function resigned(): static
    {
        return $this->state(['status' => CenterTrainerStatus::RESIGNED]);
    }
}
