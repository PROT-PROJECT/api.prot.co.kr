<?php

namespace App\Http\Requests;

use App\Utils\Regex;

// 회원 가입, 로그인, 계정 복구 (휴대폰 인증)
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
            'agrees.location' => ['nullable', 'boolean'],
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
