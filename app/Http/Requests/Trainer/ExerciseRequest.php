<?php

namespace App\Http\Requests\Trainer;

use App\Enums\BodyPart;
use App\Http\Requests\BaseFormRequest;

class ExerciseRequest extends BaseFormRequest
{
    public function index()
    {
        return [
            'part' => ['nullable', BodyPart::ruleIn()],
            'word' => ['nullable', 'string', 'max:500'],
            'per_page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
