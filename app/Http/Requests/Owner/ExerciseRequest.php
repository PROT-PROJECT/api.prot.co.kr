<?php

namespace App\Http\Requests\Owner;

use App\Enums\BodyPart;
use App\Http\Requests\BaseFormRequest;
use App\Models\Exercise;
use Illuminate\Validation\Rule;

class ExerciseRequest extends BaseFormRequest
{
    public function index()
    {
        return [
            'ownership' => ['nullable', Rule::in(Exercise::OWNERSHIPS)],
            'part' => ['nullable', BodyPart::ruleIn()],
            'word' => ['nullable', 'string', 'max:500'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
