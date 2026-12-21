<?php

namespace App\Models;

use App\Traits\AutoOrder;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class LessonJournalExercise extends BaseModel
{
    use AutoOrder, HasFactory;

    const COMMENT_MAX_LENGTH = 300;

    protected $guarded = ['id'];

    protected $casts = [
    ];

    public function getBestSet(): ?array
    {
        if ($this->weight !== null && $this->reps !== null) {
            return ['weight' => (float) $this->weight, 'reps' => (int) $this->reps];
        }

        $bestSet = $this->sets->sortByDesc(fn (LessonJournalSet $set) => [(float) $set->weight, $set->reps])->first();

        return $bestSet ? ['weight' => (float) $bestSet->weight, 'reps' => $bestSet->reps] : null;
    }

    public function clearEditedRecord(): void
    {
        if ($this->weight !== null) {
            $this->update(['weight' => null, 'reps' => null]);
        }
    }

    public function lessonJournal()
    {
        return $this->belongsTo(LessonJournal::class);
    }

    public function routineExercise()
    {
        return $this->belongsTo(RoutineExercise::class);
    }

    public function exercise()
    {
        return $this->belongsTo(Exercise::class)->withTrashed();
    }

    public function sets()
    {
        return $this->hasMany(LessonJournalSet::class);
    }
}
