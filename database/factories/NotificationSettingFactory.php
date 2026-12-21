<?php

namespace Database\Factories;

use App\Enums\NotificationSettingType;
use App\Models\NotificationSetting;
use App\Models\User;

class NotificationSettingFactory extends BaseFactory
{
    protected $model = NotificationSetting::class;

    public function definition(): array
    {
        return [
            'account_type' => (new User())->getMorphClass(),
            'account_id' => User::factory(),
            'type' => NotificationSettingType::NEWS,
            'is_enabled' => 0,
        ];
    }
}
