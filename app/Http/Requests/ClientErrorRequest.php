<?php

namespace App\Http\Requests;

class ClientErrorRequest extends BaseFormRequest
{
    public function store()
    {
        return [
            'url' => ['nullable'],
            'message' => ['nullable'],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
