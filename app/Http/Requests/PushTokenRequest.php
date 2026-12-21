<?php

namespace App\Http\Requests;

class PushTokenRequest extends BaseFormRequest
{
    public function store()
    {
        return [
            'token' => ['required', 'string', 'max:255'],
        ];
    }

    public function destroy()
    {
        return [
            'token' => ['required', 'string', 'max:255'],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
