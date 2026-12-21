<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;

class WorkoutSet extends BaseModel
{
    use HasFactory;

    protected $guarded = ['id'];

    protected $casts = [
    ];

    public function workout()
    {
        return $this->belongsTo(Workout::class);
    }

    public function routineSet()
    {
        return $this->belongsTo(RoutineSet::class);
    }

    public function exercise()
    {
        return $this->belongsTo(Exercise::class)->withTrashed();
    }
}
