<?php

namespace App\Http\Requests;

use App\Models\RoutineSet;

class WorkoutSetRequest extends BaseFormRequest
{
    public function store()
    {
        return [
            'routine_set_id' => ['required', 'integer'],
            'weight' => ['required', 'numeric', 'decimal:0,1', 'min:0', 'max:' . RoutineSet::MAX_WEIGHT],
            'reps' => ['required', 'integer', 'min:0', 'max:' . RoutineSet::MAX_REPS],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
