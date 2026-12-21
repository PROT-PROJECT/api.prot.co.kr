<?php

namespace App\Http\Requests\Owner;

use App\Http\Requests\BaseFormRequest;
use App\Utils\Regex;

class AuthRequest extends BaseFormRequest
{
    public function verifyBusinessNumber()
    {
        return [
            'business_number' => ['required', 'string', 'digits:10'],
        ];
    }

    public function signUp()
    {
        return [
            'center_name' => ['required', 'string', 'max:50'],
            'business_number' => ['required', 'string', 'digits:10'],
            'contact' => ['required', 'string', 'max:20', Regex::MOBILE_RULE],
            'address' => ['required', 'string', 'max:255'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'name' => ['required', 'string', 'max:50'],
            'email' => ['required', 'email', 'max:254'],
            'password' => ['required', 'string', Regex::PASSWORD_RULE, 'confirmed'],
            'agrees.terms' => ['accepted'],
            'agrees.privacy' => ['accepted'],
        ];
    }

    public function signIn()
    {
        return [
            'code' => ['required', 'string', 'max:20'],
            'password' => ['required', 'string', 'max:500'],
            'keep_login' => ['nullable', 'boolean'],
        ];
    }

    public function resetPassword()
    {
        return [
            'code' => ['required', 'string', 'max:20'],
            'contact' => ['required', 'string', 'max:20', Regex::MOBILE_RULE],
            'password' => ['required', 'string', Regex::PASSWORD_RULE, 'confirmed'],
        ];
    }

    public function attributes(): array
    {
        return [
            'code' => '헬스장 코드',
            'name' => '대표자 이름',
            'contact' => '대표자 휴대폰',
            'agrees.privacy' => '개인정보 수집 및 이용',
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
