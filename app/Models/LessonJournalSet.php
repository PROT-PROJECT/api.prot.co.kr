<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;

class LessonJournalSet extends BaseModel
{
    use HasFactory;

    protected $guarded = ['id'];

    protected $casts = [
    ];

    public function lessonJournalExercise()
    {
        return $this->belongsTo(LessonJournalExercise::class);
    }

    public function routineSet()
    {
        return $this->belongsTo(RoutineSet::class);
    }
}
