<?php

namespace App\Http\Requests\Trainer;

use App\Http\Requests\BaseFormRequest;

/*
 * 트레이너 기기 토큰 등록, 지우기.
 * token 은 조회 조건이라 string 이 있어야 한다. 숫자 0 이 통과하면 MySQL 이 숫자로 시작하지 않는 모든 토큰을 0 과 같다고 봐서 남의 토큰이 잡힌다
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
