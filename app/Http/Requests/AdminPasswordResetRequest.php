<?php

namespace App\Http\Requests;

use App\Utils\Regex;

class AdminPasswordResetRequest extends BaseFormRequest
{
    public function store()
    {
        return [
            'email' => ['required', 'email', 'max:254'],
        ];
    }

    public function update()
    {
        return [
            'email' => ['required', 'email', 'max:254'],
            'code' => ['required', 'digits:6'],
            'password' => ['required', 'string', Regex::PASSWORD_RULE, 'confirmed'],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
