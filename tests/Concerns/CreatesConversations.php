<?php

namespace Tests\Concerns;

use App\Enums\CenterTrainerStatus;
use App\Enums\ConversationType;
use App\Enums\TrainerUserSource;
use App\Models\Center;
use App\Models\CenterUser;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Owner;
use App\Models\Trainer;
use App\Models\TrainerUser;
use App\Models\User;
use Carbon\Carbon;

/*
 * 12 메시지 테스트(ConversationsTest, MessagesTest, BlocksTest)가 같이 쓰는 센터, 사람, 대화 만들기.
 * 2026년 5월 12일 15시를 지금으로 둔다. 강남점 대표는 박지훈, 김민수는 강남점과 짐무드 선릉점에 활동중이고, 로그인한 회원(user)은 강남점 이지훈이다
 */
trait CreatesConversations
{
    use CreatesTrainers;

    protected Center $gangnam;

    protected Center $seolleung;

    protected Owner $owner;

    protected Trainer $kimMinsu;

    // 로그인한 회원 이지훈의 강남점 명부 행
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
        // 김민수는 이지훈의 담당이다 (트레이너 코드 등록)
        TrainerUser::query()->create(['trainer_id' => $this->kimMinsu->id, 'center_user_id' => $this->leeJihoon->id, 'source' => TrainerUserSource::CODE]);
    }

    // 대화 (기본은 강남점 회원과 트레이너 대화)
    protected function createConversation(?CenterUser $centerUser, ?Trainer $trainer, string $type = ConversationType::USER_TRAINER, ?Center $center = null): Conversation
    {
        if ($type === ConversationType::USER_TRAINER && $centerUser && $trainer) {
            TrainerUser::query()->firstOrCreate(['trainer_id' => $trainer->id, 'center_user_id' => $centerUser->id], ['source' => TrainerUserSource::CODE]);
        }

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

    // 계정의 앱 경로 앞부분 (회원 /api, 트레이너 /api/trainer, 대표 /api/owner)
    protected static function getPathPrefix(User|Trainer|Owner $account): string
    {
        return match (true) {
            $account instanceof Trainer => '/api/trainer',
            $account instanceof Owner => '/api/owner',
            default => '/api',
        };
    }

    // 보낸 사람은 회원(User), 트레이너(Trainer), 대표(Owner)다 (Message sender)
    protected function createMessage(Conversation $conversation, User|Trainer|Owner $sender, array $attributes = []): Message
    {
        return Message::factory()->for($sender, 'sender')->create(['conversation_id' => $conversation->id, ...$attributes]);
    }

    // 명부 행과 이어진 회원 계정
    protected function getLinkedUser(CenterUser $centerUser): User
    {
        return User::withTrashed()->findOrFail($centerUser->user_id);
    }
}
