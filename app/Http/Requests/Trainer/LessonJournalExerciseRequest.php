<?php

namespace App\Http\Requests\Trainer;

use App\Http\Requests\BaseFormRequest;
use App\Models\RoutineSet;

class LessonJournalExerciseRequest extends BaseFormRequest
{
    public function store()
    {
        return [
            'exercises' => ['required', 'array', 'min:1'],
            'exercises.*.exercise_id' => ['required', 'integer', 'distinct'],
            'exercises.*.sets' => ['required', 'array', 'min:1'],
            'exercises.*.sets.*.weight' => ['required', 'numeric', 'decimal:0,1', 'min:0', 'max:' . RoutineSet::MAX_WEIGHT],
            'exercises.*.sets.*.reps' => ['required', 'integer', 'min:0', 'max:' . RoutineSet::MAX_REPS],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
