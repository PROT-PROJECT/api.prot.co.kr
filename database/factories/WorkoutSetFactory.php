<?php

namespace Database\Factories;

use App\Models\RoutineSet;
use App\Models\Workout;
use App\Models\WorkoutSet;

// 기본은 루틴 세트의 목표값 그대로 마친 세트다. 운동은 그 세트의 구성 운동 값을 따른다
class WorkoutSetFactory extends BaseFactory
{
    protected $model = WorkoutSet::class;

    public function definition(): array
    {
        return [
            'workout_id' => Workout::factory(),
            'routine_set_id' => RoutineSet::factory(),
            'exercise_id' => fn (array $attributes) => RoutineSet::query()->find($attributes['routine_set_id'])->routineExercise->exercise_id,
            'weight' => fn (array $attributes) => RoutineSet::query()->find($attributes['routine_set_id'])->weight,
            'reps' => fn (array $attributes) => RoutineSet::query()->find($attributes['routine_set_id'])->reps,
        ];
    }
}
