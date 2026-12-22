<?php

namespace App\Http\Requests\Trainer;

use App\Http\Requests\BaseFormRequest;

// 트레이너 대화 머리줄의 회원 차단
class BlockRequest extends BaseFormRequest
{
    public function store()
    {
        return [
            'center_user_id' => ['required', 'integer'],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
