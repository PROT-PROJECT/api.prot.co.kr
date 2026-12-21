<?php

namespace App\Http\Requests\Trainer;

use App\Http\Requests\BaseFormRequest;

class CenterExerciseRequest extends BaseFormRequest
{
    public function store()
    {
        return [
            'exercise_ids' => ['required', 'array'],
            'exercise_ids.*' => ['required', 'integer'],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
