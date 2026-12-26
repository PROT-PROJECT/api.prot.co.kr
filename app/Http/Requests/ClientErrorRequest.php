<?php

namespace App\Http\Requests;

class ClientErrorRequest extends BaseFormRequest
{
    public function store()
    {
        return [
            'url' => ['nullable', 'string'],
            'message' => ['nullable', 'string'],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
