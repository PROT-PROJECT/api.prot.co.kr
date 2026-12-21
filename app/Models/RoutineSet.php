<?php

namespace App\Models;

use App\Traits\AutoOrder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class RoutineSet extends BaseModel
{
    use AutoOrder, HasFactory;

    const MAX_WEIGHT = 999.9;
    const MAX_REPS = 999;

    protected $guarded = ['id'];

    protected $casts = [
    ];

    public function scopeOfRoutine(Builder $query, int $routineId): void
    {
        $query->whereHas('routineExercise', fn (Builder $routineExerciseQuery) => $routineExerciseQuery->where('routine_id', $routineId));
    }

    public function routineExercise()
    {
        return $this->belongsTo(RoutineExercise::class);
    }

    public function workoutSets()
    {
        return $this->hasMany(WorkoutSet::class);
    }
}
