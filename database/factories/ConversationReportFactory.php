<?php

namespace Database\Factories;

use App\Enums\ConversationReportReason;
use App\Models\Conversation;
use App\Models\ConversationReport;

class ConversationReportFactory extends BaseFactory
{
    protected $model = ConversationReport::class;

    public function definition(): array
    {
        return [
            'conversation_id' => Conversation::factory(),
            'user_id' => null,
            'trainer_id' => null,
            'reason' => ConversationReportReason::ABUSE,
            'handled_at' => null,
        ];
    }

    public function handled(): static
    {
        return $this->state(fn () => ['handled_at' => now()->format('Y-m-d H:i:s')]);
    }
}
