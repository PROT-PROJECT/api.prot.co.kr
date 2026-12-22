<?php

namespace App\Http\Requests\Trainer;

use App\Enums\NotificationSettingType;
use App\Http\Requests\BaseFormRequest;
use Illuminate\Validation\Rule;

// 트레이너 알림설정. 회원 항목(PT 신청 결과)은 받지 않는다
class NotificationSettingRequest extends BaseFormRequest
{
    public function update()
    {
        return [
            'type' => ['required', Rule::in(NotificationSettingType::forTrainer())],
            'is_enabled' => ['required', 'boolean'],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
