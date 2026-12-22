<?php

namespace App\Http\Requests\Owner;

use App\Http\Requests\BaseFormRequest;

// 대표 메시지 패널을 열 때 회원(center_user_id) 또는 트레이너(trainer_id) 하나로 대화를 연다
class ConversationRequest extends BaseFormRequest
{
    public function store()
    {
        return [
            'center_user_id' => ['nullable', 'integer', 'required_without:trainer_id', 'prohibits:trainer_id'],
            'trainer_id' => ['nullable', 'integer', 'required_without:center_user_id'],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
