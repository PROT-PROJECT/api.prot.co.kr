<?php

namespace App\Http\Requests\Trainer;

use App\Enums\Gender;
use App\Http\Requests\BaseFormRequest;
use App\Utils\Regex;

class AuthRequest extends BaseFormRequest
{
    public function signUp()
    {
        return [
            'name' => ['required', 'string', 'max:50'],
            'gender' => ['required', Gender::ruleIn()],
            'contact' => ['required', 'string', 'max:20', Regex::MOBILE_RULE],
            'agrees.terms' => ['accepted'],
            'agrees.privacy' => ['accepted'],
            'agrees.profile' => ['accepted'],
        ];
    }

    public function signIn()
    {
        return [
            'contact' => ['required', 'string', 'max:20', Regex::MOBILE_RULE],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
