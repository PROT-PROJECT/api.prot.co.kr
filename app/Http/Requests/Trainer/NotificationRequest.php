<?php

namespace App\Http\Requests\Trainer;

use App\Enums\NotificationCategory;
use App\Http\Requests\BaseFormRequest;

// 트레이너 알림 화면 (회원 알림 화면과 같은 부품)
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
