<?php

namespace App\Models;

use App\Traits\AutoOrder;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class RoutineExercise extends BaseModel
{
    use AutoOrder, HasFactory;

    protected $guarded = ['id'];

    protected $casts = [
    ];

    public function routine()
    {
        return $this->belongsTo(Routine::class)->withTrashed();
    }

    public function exercise()
    {
        return $this->belongsTo(Exercise::class)->withTrashed();
    }

    public function routineSets()
    {
        return $this->hasMany(RoutineSet::class);
    }
}
