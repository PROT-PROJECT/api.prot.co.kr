<?php

namespace Database\Factories;

use App\Enums\BodyPart;
use App\Enums\RoutineDifficulty;
use App\Models\CenterUser;
use App\Models\Routine;
use App\Models\Trainer;

class RoutineFactory extends BaseFactory
{
    protected $model = Routine::class;

    public function definition(): array
    {
        return [
            'center_user_id' => CenterUser::factory(),
            'center_id' => fn (array $attributes) => CenterUser::withTrashed()->find($attributes['center_user_id'])->center_id,
            'trainer_id' => Trainer::factory(),
            'title' => '하체 집중 루틴',
            'body_part' => BodyPart::LOWER,
            'difficulty' => $this->faker->randomElement(RoutineDifficulty::getValues()),
            'target_minutes' => 45,
            'is_draft' => 0,
        ];
    }

    public function draft(): static
    {
        return $this->state([
            'body_part' => null,
            'difficulty' => null,
            'target_minutes' => null,
            'is_draft' => 1,
        ]);
    }
}
