<?php

namespace App\Http\Requests\Trainer;

use App\Http\Requests\BaseFormRequest;

class BlockRequest extends BaseFormRequest
{
    public function store()
    {
        return [
            'center_user_id' => ['required', 'integer'],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
