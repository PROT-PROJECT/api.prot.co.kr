<?php

namespace App\Http\Requests;

/*
 * 회원 기기 토큰 등록, 지우기. 트레이너는 Trainer\PushTokenRequest 를 쓴다.
 * token 은 조회 조건이라 string 이 있어야 한다
 */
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
