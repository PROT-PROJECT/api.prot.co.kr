<?php

namespace App\Http\Requests\Trainer;

use App\Enums\NotificationSettingType;
use App\Http\Requests\BaseFormRequest;
use Illuminate\Validation\Rule;

class NotificationSettingRequest extends BaseFormRequest
{
    public function update()
    {
        return [
            'type' => ['required', Rule::in(NotificationSettingType::forTrainer())],
            'is_enabled' => ['required', 'boolean'],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
