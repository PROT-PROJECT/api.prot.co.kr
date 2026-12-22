<?php

namespace Database\Factories;

use App\Models\PushToken;
use App\Models\User;

// FCM 등록 토큰 모양 (앱 인스턴스 id, 콜론, 긴 무작위 글자)
class PushTokenFactory extends BaseFactory
{
    protected $model = PushToken::class;

    public function definition(): array
    {
        return [
            // 받는 계정은 ->for($account, 'account') 로 바꾼다 (트레이너 Trainer)
            'account_type' => (new User())->getMorphClass(),
            'account_id' => User::factory(),
            'token' => $this->faker->unique()->regexify('[A-Za-z0-9_-]{22}:APA91b[A-Za-z0-9_-]{134}'),
        ];
    }
}
