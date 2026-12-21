<?php

namespace App\Http\Requests\Owner;

use App\Http\Requests\BaseFormRequest;

class ConversationRequest extends BaseFormRequest
{
    public function store()
    {
        return [
            'center_user_id' => ['nullable', 'integer', 'required_without:trainer_id', 'prohibits:trainer_id'],
            'trainer_id' => ['nullable', 'integer', 'required_without:center_user_id'],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
