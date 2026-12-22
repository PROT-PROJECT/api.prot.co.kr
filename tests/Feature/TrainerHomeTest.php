<?php

namespace Tests\Feature;

use App\Enums\CenterTrainerStatus;
use App\Models\CenterTrainer;
use App\Models\CenterUser;
use App\Models\Trainer;
use App\Utils\Constants;
use Tests\BaseTestCase;
use Tests\Concerns\CreatesConversations;

/*
 * 03 홈과 대시보드의 트레이너앱 홈 요약 (문의 카드 읽지 않은 대화방 수, 정해야할것 03-B). 다음 수업 카드는 TrainerHomeNextLessonTest 가 본다.
 * 오늘 PT, 승인 대기, 이번달, 등록 회원 없음 판단은 08, 07, 10, 11 API 를 쓰고 그 테스트가 본다.
 * 12 메시지 테스트처럼 김민수는 강남점(지금 센터)과 짐무드 선릉점에 활동중이고 강남점 대표는 박지훈이다
 */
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
        /*
         * 보낸 사람은 로그인한 트레이너와 id 가 같은 회원(이지훈), 대표(박지훈)다. 세 계정 표의 첫 계정이라 id 가 같고, 그래도 보낸 사람을 계정 종류까지 봐서 센다.
         * 회원이 보낸 읽지 않은 메시지 2개가 있는 대화 1개, 대표가 보낸 읽지 않은 메시지가 있는 대화 1개: 메시지 수가 아니라 대화 수라 2
         */
        $this->assertEquals([$this->kimMinsu->id, $this->kimMinsu->id], [$this->user->id, $this->owner->id]);
        $userConversation = $this->createConversation($this->leeJihoon, $this->kimMinsu);
        $this->createMessage($userConversation, $this->user);
        $this->createMessage($userConversation, $this->user);
        $ownerConversation = $this->createOwnerTrainerConversation($this->kimMinsu);
        $this->createMessage($ownerConversation, $this->owner);

        // 모든 메시지를 읽은 대화
        $parkJiyoung = CenterUser::factory()->create(['center_id' => $this->gangnam->id, 'user_id' => $this->other->id]);
        $readConversation = $this->createConversation($parkJiyoung, $this->kimMinsu);
        $this->createMessage($readConversation, $this->other)->update(['read_at' => now()->subMinute()->format('Y-m-d H:i:s')]);

        // 내가 보낸 메시지만 read_at 이 null 인 대화
        $jungTaeho = CenterUser::factory()->create(['center_id' => $this->gangnam->id]);
        $sentConversation = $this->createConversation($jungTaeho, $this->kimMinsu);
        $this->createMessage($sentConversation, $this->kimMinsu);

        // 같은 트레이너의 다른 센터(짐무드 선릉점) 대화와 다른 트레이너의 대화
        $seolleungRow = CenterUser::factory()->create(['center_id' => $this->seolleung->id, 'user_id' => $this->user->id]);
        $seolleungConversation = $this->createConversation($seolleungRow, $this->kimMinsu, center: $this->seolleung);
        $this->createMessage($seolleungConversation, $this->user);
        $parkJungho = $this->createTrainer('박정호', [$this->gangnam->id => CenterTrainerStatus::ACTIVE]);
        $otherTrainerConversation = $this->createConversation($this->leeJihoon, $parkJungho);
        $this->createMessage($otherTrainerConversation, $this->user);

        $this->getHome()->assertStatus(200)->assertJsonPath('data.unread_conversation_count', 2);

        // 대화를 읽음으로 바꾼 뒤 다시 부르면 1 줄어든다
        $this->actingAs($this->kimMinsu)->json('patch', "/api/trainer/conversations/{$userConversation->id}/read")->assertStatus(200);

        $this->getHome()->assertStatus(200)->assertJsonPath('data.unread_conversation_count', 1);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_지금_센터가_없으면_읽지_않은_대화방_수를_0으로_받는다()
    {
        $conversation = $this->createConversation($this->leeJihoon, $this->kimMinsu);
        $this->createMessage($conversation, $this->user);

        // 지금 센터 소속이 퇴사(RESIGNED)인 트레이너
        CenterTrainer::query()->where('center_id', $this->gangnam->id)->where('trainer_id', $this->kimMinsu->id)->update(['status' => CenterTrainerStatus::RESIGNED]);
        $this->getHome()->assertStatus(200)->assertJsonPath('data', ['unread_conversation_count' => 0, 'next_lesson' => null]);

        // trainers.center_id 가 null 인 트레이너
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

        // 짐무드 선릉점의 읽지 않은 대화 1개만 센다. 강남점 대화는 세지 않는다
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
