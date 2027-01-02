<?php

namespace App\Http\Requests\Trainer;

use App\Http\Requests\BaseFormRequest;

/*
 * 트레이너 기기 토큰 등록, 지우기.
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
