<?php

namespace App\Http\Requests\Owner;

use App\Http\Requests\BaseFormRequest;

class PointSettingRequest extends BaseFormRequest
{
    public function update()
    {
        return [
            'is_point_enabled' => ['required', 'integer', 'in:0,1'],
        ];
    }

    public function attributes(): array
    {
        return [
            'is_point_enabled' => '포인트 제공',
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
