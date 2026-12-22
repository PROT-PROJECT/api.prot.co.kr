<?php

namespace App\Http\Requests;

// 회원 채팅 설정의 차단 목록과 대화 머리줄의 차단
class BlockRequest extends BaseFormRequest
{
    public function index()
    {
        return [
            'per_page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    public function store()
    {
        return [
            'trainer_id' => ['required', 'integer'],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
