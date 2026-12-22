<?php

namespace Database\Factories;

use App\Enums\RoutineSetType;
use App\Models\RoutineExercise;
use App\Models\RoutineSet;

// 기본은 본세트 80kg 8회 (세트 설정 화면 SET 3)
class RoutineSetFactory extends BaseFactory
{
    protected $model = RoutineSet::class;

    public function definition(): array
    {
        return [
            'routine_exercise_id' => RoutineExercise::factory(),
            'type' => RoutineSetType::MAIN,
            'weight' => 80,
            'reps' => 8,
        ];
    }
}
