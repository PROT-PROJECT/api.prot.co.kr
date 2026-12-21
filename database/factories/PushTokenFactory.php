<?php

namespace Database\Factories;

use App\Models\PushToken;
use App\Models\User;

class PushTokenFactory extends BaseFactory
{
    protected $model = PushToken::class;

    public function definition(): array
    {
        return [
            'account_type' => (new User())->getMorphClass(),
            'account_id' => User::factory(),
            'token' => $this->faker->unique()->regexify('[A-Za-z0-9_-]{22}:APA91b[A-Za-z0-9_-]{134}'),
        ];
    }
}
