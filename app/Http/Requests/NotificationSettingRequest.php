<?php

namespace App\Http\Requests;

use App\Enums\NotificationSettingType;
use Illuminate\Validation\Rule;

class NotificationSettingRequest extends BaseFormRequest
{
    public function update()
    {
        return [
            'type' => ['required', Rule::in(NotificationSettingType::forUser())],
            'is_enabled' => ['required', 'boolean'],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
