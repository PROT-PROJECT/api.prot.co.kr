<?php

namespace App\Http\Requests;

use App\Utils\Regex;

class AuthRequest extends BaseFormRequest
{
    public function signUp()
    {
        return [
            'name' => ['required', 'string', 'max:50'],
            'contact' => ['required', 'string', 'max:20', Regex::MOBILE_RULE],
            'agrees.age' => ['accepted'],
            'agrees.terms' => ['accepted'],
            'agrees.privacy' => ['accepted'],
            'agrees.marketing' => ['nullable', 'boolean'],
        ];
    }

    public function signIn()
    {
        return [
            'contact' => ['required', 'string', 'max:20', Regex::MOBILE_RULE],
        ];
    }

    public function restore()
    {
        return $this->signIn();
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
