<?php

namespace App\Http\Requests\Owner;

use App\Http\Requests\BaseFormRequest;

class BeaconRequest extends BaseFormRequest
{
    public function update()
    {
        return [
            'beacon_uuid' => ['required', 'string', 'uuid'],
            'beacon_major' => ['required', 'integer', 'between:0,65535'],
        ];
    }

    public function attributes(): array
    {
        return [
            'beacon_uuid' => 'UUID 값',
            'beacon_major' => 'Major 값',
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
