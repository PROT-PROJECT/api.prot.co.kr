<?php

namespace App\Http\Requests;

use App\Enums\WorkoutType;

class WorkoutRequest extends BaseFormRequest
{
    public function store()
    {
        return [
            'routine_id' => ['nullable', 'integer'],
        ];
    }

    public function record()
    {
        return [
            'types' => ['required', 'array', 'min:1', 'max:' . count(WorkoutType::getValues())],
            'types.*' => ['required', WorkoutType::ruleIn(), 'distinct'],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
