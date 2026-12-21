<?php

namespace App\Http\Requests;

use App\Enums\DeviceOs;

class AppInstallClickRequest extends BaseFormRequest
{
    public function store()
    {
        return [
            'center_id' => ['nullable', 'integer', 'min:1'],
            'device_os' => ['required', 'string', DeviceOs::ruleIn()],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
