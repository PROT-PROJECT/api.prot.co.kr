<?php

namespace Database\Factories;

use App\Enums\ConversationType;
use App\Models\Center;
use App\Models\CenterUser;
use App\Models\Conversation;
use App\Models\Trainer;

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

    public function ownerUser(): static
    {
        return $this->state([
            'type' => ConversationType::OWNER_USER,
            'trainer_id' => null,
        ]);
    }

    public function ownerTrainer(): static
    {
        return $this->state([
            'type' => ConversationType::OWNER_TRAINER,
            'center_user_id' => null,
        ]);
    }
}
