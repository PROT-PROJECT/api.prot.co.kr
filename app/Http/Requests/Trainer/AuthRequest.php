<?php

namespace App\Http\Requests\Trainer;

use App\Enums\Gender;
use App\Http\Requests\BaseFormRequest;
use App\Utils\Regex;

// 트레이너 가입, 로그인 (휴대폰 인증, 정해야할것 00-2)
class AuthRequest extends BaseFormRequest
{
    public function signUp()
    {
        return [
            'name' => ['required', 'string', 'max:50'],
            // 성별은 선택. 수집·이용과 공개에 모두 동의해야 저장한다
            'gender' => ['nullable', Gender::ruleIn()],
            'contact' => ['required', 'string', 'max:20', Regex::MOBILE_RULE],
            'agrees.terms' => ['accepted'],
            'agrees.privacy' => ['accepted'],
            // 프로필 공개와 소속 헬스장, 회원에게 개인정보 제공. 동의 시각은 terms_agreed_at 이다
            'agrees.profile' => ['accepted'],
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
