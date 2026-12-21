<?php

namespace App\Http\Requests\Owner;

use App\Http\Requests\BaseFormRequest;

class CenterExerciseRequest extends BaseFormRequest
{
    public function store()
    {
        return self::exerciseIdsRules();
    }

    public function destroy()
    {
        return self::exerciseIdsRules();
    }

    private static function exerciseIdsRules(): array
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
