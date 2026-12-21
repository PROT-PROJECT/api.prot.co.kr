<?php

namespace Database\Factories;

use App\Models\Exercise;
use App\Models\Routine;
use App\Models\RoutineExercise;

class RoutineExerciseFactory extends BaseFactory
{
    protected $model = RoutineExercise::class;

    public function definition(): array
    {
        return [
            'routine_id' => Routine::factory(),
            'exercise_id' => Exercise::factory(),
            'rest_seconds' => null,
            'tempo' => null,
            'target_rpe' => null,
            'comment' => null,
        ];
    }
}
