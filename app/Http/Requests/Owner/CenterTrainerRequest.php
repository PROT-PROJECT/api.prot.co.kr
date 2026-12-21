<?php

namespace App\Http\Requests\Owner;

use App\Enums\CenterTrainerStatus;
use App\Http\Requests\BaseFormRequest;

class CenterTrainerRequest extends BaseFormRequest
{
    public function index()
    {
        return [
            'status' => ['nullable', CenterTrainerStatus::ruleIn()],
            'word' => ['nullable', 'string', 'max:50'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    public function update()
    {
        return [
            'name' => ['required', 'string', 'max:50'],
            'status' => ['required', CenterTrainerStatus::ruleIn()],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
