<?php

namespace App\Http\Requests\Trainer;

use App\Http\Requests\BaseFormRequest;

class CenterTrainerRequest extends BaseFormRequest
{
    public function store()
    {
        return [
            'code' => ['required', 'string', 'size:5'],
            'center_id' => ['nullable', 'integer'],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
