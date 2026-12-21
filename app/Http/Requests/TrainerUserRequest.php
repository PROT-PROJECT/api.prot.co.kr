<?php

namespace App\Http\Requests;

use App\Utils\Constants;

class TrainerUserRequest extends BaseFormRequest
{
    public function store()
    {
        return [
            'trainer_code' => ['required', 'string', 'size:' . Constants::CODE_LENGTH],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
