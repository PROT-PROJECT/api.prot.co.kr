<?php

namespace App\Http\Requests\Owner;

use App\Http\Requests\BaseFormRequest;
use App\Utils\Regex;

// 대표 센터 가입, 로그인, 비밀번호 찾기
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
            'opened_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'address' => ['required', 'string', 'max:255'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'name' => ['required', 'string', 'max:50'],
            'email' => ['nullable', 'email', 'max:254'],
            'password' => ['required', 'string', Regex::PASSWORD_RULE, 'confirmed'],
            'agrees.terms' => ['accepted'],
            'agrees.privacy' => ['accepted'],
        ];
    }

    // 헬스장 코드는 조회 조건이라 string 이 있어야 JSON 숫자 0 이 MySQL 에서 숫자로 시작하지 않는 코드와 같다고 보이지 않는다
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

    // 대표 웹 화면의 항목 이름 (공통 이름의 code 는 인증번호다)
    public function attributes(): array
    {
        return [
            'code' => '헬스장 코드',
            'name' => '대표자 이름',
            'contact' => '대표자 휴대폰',
            'agrees.privacy' => '개인정보 수집 및 이용',
            'opened_on' => '개업일',
        ];
    }

    public function messages(): array
    {
        return [
            ...parent::messages(),
            'opened_on.before_or_equal' => '개업일은 오늘까지의 날짜만 입력할 수 있습니다.',
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
