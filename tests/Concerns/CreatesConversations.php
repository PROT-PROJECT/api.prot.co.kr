<?php

namespace Tests\Concerns;

use App\Enums\CenterTrainerStatus;
use App\Enums\ConversationType;
use App\Models\Center;
use App\Models\CenterUser;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Owner;
use App\Models\Trainer;
use App\Models\User;
use Carbon\Carbon;

trait CreatesConversations
{
    use CreatesTrainers;

    protected Center $gangnam;

    protected Center $seolleung;

    protected Owner $owner;

    protected Trainer $kimMinsu;

    protected CenterUser $leeJihoon;

    protected function setUpConversationPeople(): void
    {
        $this->travelTo(Carbon::parse('2026-05-12 15:00:00'));

        $this->owner = Owner::factory()->create(['name' => '박지훈']);
        $this->gangnam = Center::factory()->create(['name' => '스트롱핏 강남점', 'owner_id' => $this->owner->id]);
        $this->owner->update(['center_id' => $this->gangnam->id]);
        $this->seolleung = Center::factory()->create(['name' => '짐무드 선릉점']);

        $this->kimMinsu = $this->createTrainer('김민수', [$this->gangnam->id => CenterTrainerStatus::ACTIVE, $this->seolleung->id => CenterTrainerStatus::ACTIVE]);

        $this->user->update(['name' => '이지훈', 'center_id' => $this->gangnam->id]);
        $this->leeJihoon = CenterUser::factory()->create(['center_id' => $this->gangnam->id, 'user_id' => $this->user->id]);
    }

    protected function createConversation(?CenterUser $centerUser, ?Trainer $trainer, string $type = ConversationType::USER_TRAINER, ?Center $center = null): Conversation
    {
        return Conversation::factory()->create([
            'center_id' => ($center ?? $this->gangnam)->id,
            'type' => $type,
            'center_user_id' => $centerUser?->id,
            'trainer_id' => $trainer?->id,
        ]);
    }

    protected function createOwnerUserConversation(CenterUser $centerUser): Conversation
    {
        return $this->createConversation($centerUser, null, ConversationType::OWNER_USER);
    }

    protected function createOwnerTrainerConversation(Trainer $trainer): Conversation
    {
        return $this->createConversation(null, $trainer, ConversationType::OWNER_TRAINER);
    }

    protected static function getPathPrefix(User|Trainer|Owner $account): string
    {
        return match (true) {
            $account instanceof Trainer => '/api/trainer',
            $account instanceof Owner => '/api/owner',
            default => '/api',
        };
    }

    protected function createMessage(Conversation $conversation, User|Trainer|Owner $sender, array $attributes = []): Message
    {
        return Message::factory()->for($sender, 'sender')->create(['conversation_id' => $conversation->id, ...$attributes]);
    }

    protected function getLinkedUser(CenterUser $centerUser): User
    {
        return User::withTrashed()->findOrFail($centerUser->user_id);
    }
}
