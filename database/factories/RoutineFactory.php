<?php

namespace Database\Factories;

use App\Enums\BodyPart;
use App\Enums\RoutineDifficulty;
use App\Models\CenterUser;
use App\Models\Routine;
use App\Models\Trainer;

// 기본은 저장한 하체 루틴이다. 센터는 명부 행 값을 따른다. 운동과 세트는 RoutineExercise, RoutineSet 팩토리로 붙인다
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

    // 임시저장. 이름만 있으면 저장된다 (정해야할것 09-E)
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
