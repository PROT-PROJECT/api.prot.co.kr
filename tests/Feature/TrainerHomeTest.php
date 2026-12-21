<?php

namespace Tests\Feature;

use App\Enums\CenterTrainerStatus;
use App\Models\CenterTrainer;
use App\Models\CenterUser;
use App\Models\Trainer;
use App\Utils\Constants;
use Tests\BaseTestCase;
use Tests\Concerns\CreatesConversations;

class TrainerHomeTest extends BaseTestCase
{
    use CreatesConversations;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpConversationPeople();
    }

    private function getHome(?Trainer $trainer = null)
    {
        return $this->actingAs($trainer ?? $this->kimMinsu)->json('get', '/api/trainer/home');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_홈_요약을_조회할_수_있다()
    {
        $conversation = $this->createConversation($this->leeJihoon, $this->kimMinsu);
        $this->createMessage($conversation, $this->user, ['body' => '오늘 수업 시간 바꿀 수 있을까요?']);

        $this->getHome()
            ->assertStatus(200)
            ->assertJsonPath('data', ['unread_conversation_count' => 1, 'next_lesson' => null]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_읽지_않은_대화방_수를_조회할_수_있다()
    {
        $this->assertEquals([$this->kimMinsu->id, $this->kimMinsu->id], [$this->user->id, $this->owner->id]);
        $userConversation = $this->createConversation($this->leeJihoon, $this->kimMinsu);
        $this->createMessage($userConversation, $this->user);
        $this->createMessage($userConversation, $this->user);
        $ownerConversation = $this->createOwnerTrainerConversation($this->kimMinsu);
        $this->createMessage($ownerConversation, $this->owner);

        $parkJiyoung = CenterUser::factory()->create(['center_id' => $this->gangnam->id, 'user_id' => $this->other->id]);
        $readConversation = $this->createConversation($parkJiyoung, $this->kimMinsu);
        $this->createMessage($readConversation, $this->other)->update(['read_at' => now()->subMinute()->format('Y-m-d H:i:s')]);

        $jungTaeho = CenterUser::factory()->create(['center_id' => $this->gangnam->id]);
        $sentConversation = $this->createConversation($jungTaeho, $this->kimMinsu);
        $this->createMessage($sentConversation, $this->kimMinsu);

        $seolleungRow = CenterUser::factory()->create(['center_id' => $this->seolleung->id, 'user_id' => $this->user->id]);
        $seolleungConversation = $this->createConversation($seolleungRow, $this->kimMinsu, center: $this->seolleung);
        $this->createMessage($seolleungConversation, $this->user);
        $parkJungho = $this->createTrainer('박정호', [$this->gangnam->id => CenterTrainerStatus::ACTIVE]);
        $otherTrainerConversation = $this->createConversation($this->leeJihoon, $parkJungho);
        $this->createMessage($otherTrainerConversation, $this->user);

        $this->getHome()->assertStatus(200)->assertJsonPath('data.unread_conversation_count', 2);

        $this->actingAs($this->kimMinsu)->json('patch', "/api/trainer/conversations/{$userConversation->id}/read")->assertStatus(200);

        $this->getHome()->assertStatus(200)->assertJsonPath('data.unread_conversation_count', 1);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_지금_센터가_없으면_읽지_않은_대화방_수를_0으로_받는다()
    {
        $conversation = $this->createConversation($this->leeJihoon, $this->kimMinsu);
        $this->createMessage($conversation, $this->user);

        CenterTrainer::query()->where('center_id', $this->gangnam->id)->where('trainer_id', $this->kimMinsu->id)->update(['status' => CenterTrainerStatus::RESIGNED]);
        $this->getHome()->assertStatus(200)->assertJsonPath('data', ['unread_conversation_count' => 0, 'next_lesson' => null]);

        $noCenterTrainer = Trainer::factory()->create(['center_id' => null]);
        $this->getHome($noCenterTrainer)->assertStatus(200)->assertJsonPath('data', ['unread_conversation_count' => 0, 'next_lesson' => null]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_지금_센터를_바꾸면_그_센터의_읽지_않은_대화방만_센다()
    {
        $gangnamConversation = $this->createConversation($this->leeJihoon, $this->kimMinsu);
        $this->createMessage($gangnamConversation, $this->user);

        $seolleungRow = CenterUser::factory()->create(['center_id' => $this->seolleung->id, 'user_id' => $this->other->id]);
        $seolleungConversation = $this->createConversation($seolleungRow, $this->kimMinsu, center: $this->seolleung);
        $this->createMessage($seolleungConversation, $this->other);
        $this->createMessage($this->createConversation(CenterUser::factory()->create(['center_id' => $this->seolleung->id]), $this->kimMinsu, center: $this->seolleung), $this->kimMinsu);

        $this->actingAs($this->kimMinsu)->json('patch', "/api/trainer/centers/{$this->seolleung->id}/select")->assertStatus(200);

        $this->getHome()->assertStatus(200)->assertJsonPath('data.unread_conversation_count', 1);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_트레이너_홈_요약을_조회할_수_없다()
    {
        $this->actingAs($this->user)
            ->json('get', '/api/trainer/home')
            ->assertStatus(401)
            ->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE);
    }
}
