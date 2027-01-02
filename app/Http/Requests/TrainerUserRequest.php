<?php

namespace App\Http\Requests;

use App\Utils\Constants;

// 회원 트레이너 코드 등록 (트레이너 등록_회원)
class TrainerUserRequest extends BaseFormRequest
{
    /*
     * 5칸 코드를 이어 붙인 트레이너 코드. 조회 조건 글자 값이라 string 을 둔다.
     */
    public function store()
    {
        return [
            'trainer_code' => ['required', 'string', 'size:' . Constants::CODE_LENGTH],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
