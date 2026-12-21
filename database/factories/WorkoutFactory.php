<?php

namespace Database\Factories;

use App\Models\Routine;
use App\Models\Workout;

class WorkoutFactory extends BaseFactory
{
    protected $model = Workout::class;

    public function definition(): array
    {
        return [
            'routine_id' => Routine::factory(),
            'center_id' => fn (array $attributes) => Routine::withTrashed()->find($attributes['routine_id'])->center_id,
            'center_user_id' => fn (array $attributes) => Routine::withTrashed()->find($attributes['routine_id'])->center_user_id,
            'started_at' => now()->format('Y-m-d H:i:s'),
            'ended_at' => null,
        ];
    }
}
