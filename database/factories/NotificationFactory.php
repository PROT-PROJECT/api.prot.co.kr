<?php

namespace Database\Factories;

use App\Enums\NotificationType;
use App\Models\Notification;
use App\Models\User;

class NotificationFactory extends BaseFactory
{
    protected $model = Notification::class;

    public function definition(): array
    {
        return [
            'account_type' => (new User())->getMorphClass(),
            'account_id' => User::factory(),
            'type' => NotificationType::NOTICE_PUBLISHED,
            'title' => $this->faker->randomElement(['5월 휴무 안내 (어린이날)', '4월 휴무 안내', '샤워실 공사 안내']),
            'message' => '새 공지가 등록됐어요',
            'notifiable_type' => null,
            'notifiable_id' => null,
            'read_at' => null,
        ];
    }

    public function read(): static
    {
        return $this->state(fn () => ['read_at' => now()]);
    }

    public function daysAgo(int $days): static
    {
        return $this->state(fn () => [
            'created_at' => now()->subDays($days),
            'updated_at' => now()->subDays($days),
        ]);
    }
}
