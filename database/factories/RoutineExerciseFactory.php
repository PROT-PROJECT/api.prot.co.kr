<?php

namespace Database\Factories;

use App\Models\Exercise;
use App\Models\Routine;
use App\Models\RoutineExercise;

// 기본은 세트 간 설정(휴식, 템포, 목표 RPE, 코멘트)을 비운 구성 운동이다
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
