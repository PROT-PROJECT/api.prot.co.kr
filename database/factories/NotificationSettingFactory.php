<?php

namespace Database\Factories;

use App\Enums\NotificationSettingType;
use App\Models\NotificationSetting;
use App\Models\User;

// 기본은 소식 공지(NEWS)를 끈 행이다 (행이 없으면 켜짐이라 꺼진 행을 만들 때 쓴다)
class NotificationSettingFactory extends BaseFactory
{
    protected $model = NotificationSetting::class;

    public function definition(): array
    {
        return [
            // 받는 계정은 ->for($account, 'account') 로 바꾼다 (트레이너 Trainer)
            'account_type' => (new User())->getMorphClass(),
            'account_id' => User::factory(),
            'type' => NotificationSettingType::NEWS,
            'is_enabled' => 0,
        ];
    }
}
