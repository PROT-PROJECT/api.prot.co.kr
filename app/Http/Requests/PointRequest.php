<?php

namespace App\Http\Requests;

class PointRequest extends BaseFormRequest
{
    public function histories()
    {
        return [
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
