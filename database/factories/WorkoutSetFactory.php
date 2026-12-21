<?php

namespace Database\Factories;

use App\Models\RoutineSet;
use App\Models\Workout;
use App\Models\WorkoutSet;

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
