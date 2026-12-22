<?php

namespace App\Http\Requests;

use App\Enums\NotificationSettingType;
use Illuminate\Validation\Rule;

// 회원 알림설정. 트레이너 항목(PT 예약 알림)은 받지 않는다
class NotificationSettingRequest extends BaseFormRequest
{
    public function update()
    {
        return [
            'type' => ['required', Rule::in(NotificationSettingType::forUser())],
            'is_enabled' => ['required', 'boolean'],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
