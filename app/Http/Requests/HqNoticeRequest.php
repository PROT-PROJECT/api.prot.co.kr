<?php

namespace App\Http\Requests;

class HqNoticeRequest extends BaseFormRequest
{
    public function store()
    {
        return [
            'title' => ['required', 'string', 'max:100'],
            'body' => ['required', 'string', 'max:2000'],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
