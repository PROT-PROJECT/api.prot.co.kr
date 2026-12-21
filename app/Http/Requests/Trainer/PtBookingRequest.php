<?php

namespace App\Http\Requests\Trainer;

use App\Http\Requests\BaseFormRequest;

class PtBookingRequest extends BaseFormRequest
{
    public function index()
    {
        return [
            'is_responded' => ['required', 'boolean'],
            'per_page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
