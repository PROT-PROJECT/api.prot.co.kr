<?php

namespace Database\Factories;

use App\Enums\ConversationType;
use App\Models\Center;
use App\Models\CenterUser;
use App\Models\Conversation;
use App\Models\Trainer;

// 기본은 회원과 트레이너 대화다. 명부 행은 대화 센터의 앱 계정과 이어진 회원이다
class ConversationFactory extends BaseFactory
{
    protected $model = Conversation::class;

    public function definition(): array
    {
        return [
            'center_id' => Center::factory(),
            'type' => ConversationType::USER_TRAINER,
            'center_user_id' => fn (array $attributes) => CenterUser::factory()->create(['center_id' => $attributes['center_id']])->id,
            'trainer_id' => Trainer::factory(),
        ];
    }

    // 대표와 회원 대화 (대표 쪽은 센터의 대표)
    public function ownerUser(): static
    {
        return $this->state([
            'type' => ConversationType::OWNER_USER,
            'trainer_id' => null,
        ]);
    }

    // 대표와 트레이너 대화
    public function ownerTrainer(): static
    {
        return $this->state([
            'type' => ConversationType::OWNER_TRAINER,
            'center_user_id' => null,
        ]);
    }
}
