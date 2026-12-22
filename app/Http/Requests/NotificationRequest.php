<?php

namespace App\Http\Requests;

use App\Enums\NotificationCategory;

// 회원 알림 화면. 트레이너는 Trainer\NotificationRequest 를 쓴다
class NotificationRequest extends BaseFormRequest
{
    // category 를 보내지 않으면 칩 "전체" 다
    public function index()
    {
        return [
            'category' => ['nullable', NotificationCategory::ruleIn()],
            'per_page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    public function summary()
    {
        return [
            'category' => ['nullable', NotificationCategory::ruleIn()],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
