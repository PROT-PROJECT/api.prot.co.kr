<?php

namespace Tests\Feature;

use App\Enums\CenterTrainerStatus;
use App\Enums\ConversationType;
use App\Models\Block;
use App\Models\CenterUser;
use App\Models\Conversation;
use App\Models\ConversationReport;
use App\Models\Message;
use App\Models\Trainer;
use App\Models\User;
use App\Utils\Constants;
use Tests\BaseTestCase;
use Tests\Concerns\CreatesConversations;

/*
 * 12 메시지의 대화방: 회원 대화 목록, 트레이너와 대화 열기, 대화 상세, 읽음과 대화 Resource, 관리자 대화 목록과 상세, 공용 수정 막기.
 * 메시지 목록과 보내기, 트레이너와 대표 대화 API 는 MessagesTest, 차단은 BlocksTest 가 본다
 */
class ConversationsTest extends BaseTestCase
{
    use CreatesConversations;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpConversationPeople();
    }

    private function getConversations(array $data = [])
    {
        return $this->actingAs($this->user)->json('get', '/api/conversations', $data);
    }

    private function openConversation(array $data)
    {
        return $this->actingAs($this->user)->json('post', '/api/conversations', $data);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_지금_센터의_대화_목록을_최근_메시지순으로_조회할_수_있다()
    {
        $choiSeoyeon = $this->createTrainer('최서연', [$this->gangnam->id => CenterTrainerStatus::ACTIVE]);
        $kimMinsuConversation = $this->createConversation($this->leeJihoon, $this->kimMinsu);
        $choiSeoyeonConversation = $this->createConversation($this->leeJihoon, $choiSeoyeon);
        $ownerConversation = $this->createOwnerUserConversation($this->leeJihoon);

        // 메시지 id 가 클수록 최근이다. 김민수 대화가 먼저 열렸어도 마지막 메시지가 가장 최근이라 맨 위다
        $this->createMessage($choiSeoyeonConversation, $choiSeoyeon, ['body' => '네 그때 뵙겠습니다 😊']);
        $this->createMessage($ownerConversation, $this->owner, ['body' => '이번 주 휴관 안내드립니다.']);
        $this->createMessage($kimMinsuConversation, $this->kimMinsu, ['body' => '다음 수업 때 뵙겠습니다!']);

        $response = $this->getConversations(['per_page' => 2])->assertStatus(200)->assertJsonPath('meta.total', 3);

        $this->assertEquals([$kimMinsuConversation->id, $ownerConversation->id], collect($response->json('data'))->pluck('id')->all());
        $this->assertEquals('다음 수업 때 뵙겠습니다!', $response->json('data.0.latest_message.body'));
        $this->assertEquals('김민수', $response->json('data.0.trainer.name'));

        $this->assertEquals([$choiSeoyeonConversation->id], collect($this->getConversations(['per_page' => 2, 'page' => 2])->json('data'))->pluck('id')->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_메시지가_없는_대화를_목록에서_보지_않는다()
    {
        $this->createConversation($this->leeJihoon, $this->kimMinsu);

        $this->getConversations()->assertStatus(200)->assertJsonPath('meta.total', 0);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_다른_센터_명부_행의_대화를_목록에서_보지_않는다()
    {
        // 같은 회원이 예전에 다닌 선릉점 명부 행의 대화
        $seolleungCenterUser = CenterUser::factory()->create(['center_id' => $this->seolleung->id, 'user_id' => $this->user->id]);
        $seolleungConversation = $this->createConversation($seolleungCenterUser, $this->kimMinsu, center: $this->seolleung);
        $this->createMessage($seolleungConversation, $this->kimMinsu);

        $gangnamConversation = $this->createConversation($this->leeJihoon, $this->kimMinsu);
        $this->createMessage($gangnamConversation, $this->kimMinsu);

        $this->assertEquals([$gangnamConversation->id], collect($this->getConversations()->assertStatus(200)->json('data'))->pluck('id')->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_명부_행이_없으면_대화_목록을_조회할_수_없다()
    {
        $this->user->update(['center_id' => $this->seolleung->id]);

        $this->getConversations()->assertStatus(403)->assertJsonPath('message', '선택한 헬스장이 없습니다.');
    }

    private function getUnreadCount()
    {
        return $this->actingAs($this->user)->json('get', '/api/conversations/unread-count');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_읽지_않은_대화_수를_조회할_수_있다()
    {
        $conversation = $this->createConversation($this->leeJihoon, $this->kimMinsu);
        $this->createMessage($conversation, $this->kimMinsu, ['body' => '다음 수업 때 뵙겠습니다!']);

        $this->getUnreadCount()
            ->assertStatus(200)
            ->assertJsonPath('data', ['unread_conversation_count' => 1]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_회원의_읽지_않은_대화_수를_조회할_수_있다()
    {
        /*
         * 대화 목록과 같은 대화(지금 센터 명부 행, 회원과 트레이너, 대표와 회원) 가운데 상대가 보낸 읽지 않은 메시지가 있는 대화 수다 (메시지 수가 아니다, 트레이너 홈 문의 카드와 같은 기준).
         * 보낸 사람은 로그인한 회원과 id 가 같은 트레이너(김민수), 대표(박지훈)다. 세 계정 표의 첫 계정이라 id 가 같고, 그래도 보낸 사람을 계정 종류까지 봐서 센다
         */
        $this->assertEquals([$this->user->id, $this->user->id], [$this->kimMinsu->id, $this->owner->id]);
        $trainerConversation = $this->createConversation($this->leeJihoon, $this->kimMinsu);
        $this->createMessage($trainerConversation, $this->kimMinsu);
        $this->createMessage($trainerConversation, $this->kimMinsu);
        $ownerConversation = $this->createOwnerUserConversation($this->leeJihoon);
        $this->createMessage($ownerConversation, $this->owner);

        // 모든 메시지를 읽은 대화
        $choiSeoyeon = $this->createTrainer('최서연', [$this->gangnam->id => CenterTrainerStatus::ACTIVE]);
        $readConversation = $this->createConversation($this->leeJihoon, $choiSeoyeon);
        $this->createMessage($readConversation, $choiSeoyeon)->update(['read_at' => now()->subMinute()->format('Y-m-d H:i:s')]);

        // 내가 보낸 메시지만 read_at 이 null 인 대화
        $parkJungho = $this->createTrainer('박정호', [$this->gangnam->id => CenterTrainerStatus::ACTIVE]);
        $this->createMessage($this->createConversation($this->leeJihoon, $parkJungho), $this->user);

        // 내 다른 센터(짐무드 선릉점) 명부 행의 대화, 다른 회원의 대화, 대표와 트레이너 대화
        $seolleungRow = CenterUser::factory()->create(['center_id' => $this->seolleung->id, 'user_id' => $this->user->id]);
        $this->createMessage($this->createConversation($seolleungRow, $this->kimMinsu, center: $this->seolleung), $this->kimMinsu);
        $parkJiyoung = CenterUser::factory()->create(['center_id' => $this->gangnam->id, 'user_id' => $this->other->id]);
        $this->createMessage($this->createConversation($parkJiyoung, $this->kimMinsu), $this->kimMinsu);
        $this->createMessage($this->createOwnerTrainerConversation($this->kimMinsu), $this->owner);

        $this->getUnreadCount()->assertStatus(200)->assertJsonPath('data.unread_conversation_count', 2);

        // 대화를 읽음으로 바꾼 뒤 다시 부르면 1 줄어든다
        $this->actingAs($this->user)->json('patch', "/api/conversations/{$trainerConversation->id}/read")->assertStatus(200);

        $this->getUnreadCount()->assertStatus(200)->assertJsonPath('data.unread_conversation_count', 1);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_지금_센터_명부_행이_없으면_읽지_않은_대화_수를_0으로_받는다()
    {
        // 홈이 들어올 때마다 부르는 점이라 실패 알림 대신 0 이다 (트레이너 홈 문의 카드와 같다). 대화 목록은 '선택한 헬스장이 없습니다.' 로 막는다
        $conversation = $this->createConversation($this->leeJihoon, $this->kimMinsu);
        $this->createMessage($conversation, $this->kimMinsu);

        // 지금 센터의 명부 행이 없는 회원 (대표가 명부에서 지웠다)
        $this->leeJihoon->delete();
        $this->getUnreadCount()->assertStatus(200)->assertJsonPath('data', ['unread_conversation_count' => 0]);

        // 지금 센터를 고르지 않은 회원
        $this->user->update(['center_id' => null]);
        $this->getUnreadCount()->assertStatus(200)->assertJsonPath('data', ['unread_conversation_count' => 0]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_회원_읽지_않은_대화_수를_조회할_수_없다()
    {
        $this->actingAs($this->kimMinsu)
            ->json('get', '/api/conversations/unread-count')
            ->assertStatus(401)
            ->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_트레이너와_대화를_열_수_있다()
    {
        $data = $this->openConversation(['trainer_id' => $this->kimMinsu->id])->assertStatus(200)->json('data');

        $conversation = Conversation::query()->sole();
        $this->assertEquals([$this->gangnam->id, ConversationType::USER_TRAINER, $this->leeJihoon->id, $this->kimMinsu->id], [
            $conversation->center_id, $conversation->type, $conversation->center_user_id, $conversation->trainer_id,
        ]);
        $this->assertEquals([$conversation->id, '김민수', null], [$data['id'], $data['trainer']['name'], $data['block_id']]);
        // 회원 경로에서 트레이너 연락처는 내려가지 않는다
        $this->assertArrayNotHasKey('contact', $data['trainer']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_트레이너와_대화를_열_때_트레이너_명부_행_센터_순서로_잡는다()
    {
        // 잠그는 순서는 트레이너, 명부 행, 센터다 (07 예약 신청, 수락과 같다). 반대면 같은 회원의 체크인, 예약 수락과 MySQL 에서 교착하는데 SQLite 테스트 DB 로는 재현되지 않아 잡는 순서만 본다
        $lockOrder = $this->recordLockOrder([$this->kimMinsu, $this->leeJihoon, $this->gangnam], [Conversation::class]);

        $this->openConversation(['trainer_id' => $this->kimMinsu->id])->assertStatus(200);

        $this->assertEquals(['Trainer', 'CenterUser', 'Center', 'new Conversation'], $lockOrder->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_이미_있는_대화를_다시_열면_같은_대화를_받는다()
    {
        // 동시에 두 번 들어오는 경우는 센터 행 잠금(Conversation::open)으로 막는다. 테스트 DB 가 SQLite 라 재현되지 않아 MySQL 에서 두 요청을 동시에 보내 확인한다
        $firstId = $this->openConversation(['trainer_id' => $this->kimMinsu->id])->assertStatus(200)->json('data.id');
        $secondId = $this->openConversation(['trainer_id' => $this->kimMinsu->id])->assertStatus(200)->json('data.id');

        $this->assertEquals($firstId, $secondId);
        $this->assertEquals(1, Conversation::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_지금_센터에서_활동하지_않는_트레이너와_대화를_열_수_없다()
    {
        $otherCenterTrainer = $this->createTrainer('이지원', [$this->seolleung->id => CenterTrainerStatus::ACTIVE]);
        $onLeave = $this->createTrainer('노수민', [$this->gangnam->id => CenterTrainerStatus::ON_LEAVE]);
        $resigned = $this->createTrainer('조현우', [$this->gangnam->id => CenterTrainerStatus::RESIGNED]);
        // trainer_id 는 트레이너 표의 id 다. 어느 센터에도 소속되지 않은 트레이너도 막는다
        $unaffiliated = Trainer::factory()->create();

        foreach ([999999, $unaffiliated->id, $otherCenterTrainer->id, $onLeave->id, $resigned->id] as $trainerId) {
            $this->openConversation(['trainer_id' => $trainerId])->assertStatus(403)->assertJsonPath('message', '지금 헬스장의 트레이너가 아닙니다.');
        }

        $this->assertEquals(0, Conversation::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_명부_행이_없으면_대화를_열_수_없다()
    {
        $this->leeJihoon->delete();

        $this->openConversation(['trainer_id' => $this->kimMinsu->id])->assertStatus(403)->assertJsonPath('message', '선택한 헬스장이 없습니다.');
        $this->assertEquals(0, Conversation::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_대화_상세를_조회할_수_있다()
    {
        $conversation = $this->createConversation($this->leeJihoon, $this->kimMinsu);

        $data = $this->json('get', "/api/conversations/{$conversation->id}")->assertStatus(200)->json('data');

        $this->assertEquals(['이지훈', '김민수', null], [$data['center_user']['name'], $data['trainer']['name'], $data['block_id']]);
        // 회원과 트레이너 대화에는 대표가 없다
        $this->assertArrayNotHasKey('owner', $data);

        // 대표와의 대화는 대표 이름이 있고 차단 상태가 없다 (프론트가 차단 버튼을 그리지 않는다)
        $ownerConversation = $this->createOwnerUserConversation($this->leeJihoon);
        $data = $this->json('get', "/api/conversations/{$ownerConversation->id}")->assertStatus(200)->json('data');
        $this->assertEquals(['박지훈', null], [$data['owner']['name'], $data['trainer']]);
        $this->assertArrayNotHasKey('block_id', $data);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_자기_대화가_아니면_상세를_조회할_수_없다()
    {
        $parkJiyoung = $this->createCenterUser($this->gangnam->id, '박지영');
        $otherUserConversation = $this->createConversation($parkJiyoung, $this->kimMinsu);
        $ownerTrainerConversation = $this->createOwnerTrainerConversation($this->kimMinsu);

        foreach ([$otherUserConversation, $ownerTrainerConversation] as $conversation) {
            $this->actingAs($this->user)->json('get', "/api/conversations/{$conversation->id}")
                ->assertStatus(403)
                ->assertJsonPath('message', '참여하지 않은 대화입니다.');
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_받은_메시지를_읽음으로_바꿀_수_있다()
    {
        $conversation = $this->createConversation($this->leeJihoon, $this->kimMinsu);
        $mine = $this->createMessage($conversation, $this->user);
        $received = $this->createMessage($conversation, $this->kimMinsu);
        $this->assertEquals(1, $this->getConversations()->json('data.0.unread_count'));

        $this->json('patch', "/api/conversations/{$conversation->id}/read")->assertStatus(200);

        $this->assertEquals('2026-05-12 15:00:00', $received->fresh()->read_at);
        // 내가 보낸 메시지의 읽은 시각은 상대가 채운다
        $this->assertNull($mine->fresh()->read_at);
        $this->assertEquals(0, $this->getConversations()->json('data.0.unread_count'));

        // 되돌리지 않고, 이미 읽은 메시지의 시각도 그대로다
        $this->travel(5)->minutes();
        $this->json('patch', "/api/conversations/{$conversation->id}/read")->assertStatus(200);
        $this->assertEquals('2026-05-12 15:00:00', $received->fresh()->read_at);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_자기_대화가_아니면_읽음으로_바꿀_수_없다()
    {
        $parkJiyoung = $this->createCenterUser($this->gangnam->id, '박지영');
        $conversation = $this->createConversation($parkJiyoung, $this->kimMinsu);
        $message = $this->createMessage($conversation, $this->kimMinsu);

        $this->json('patch', "/api/conversations/{$conversation->id}/read")->assertStatus(403)->assertJsonPath('message', '참여하지 않은 대화입니다.');
        $this->assertNull($message->fresh()->read_at);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_트레이너를_조회할_수_있다()
    {
        $conversation = $this->createConversation($this->leeJihoon, $this->kimMinsu);
        $this->createMessage($conversation, $this->kimMinsu);
        $this->kimMinsu->delete();

        $trainer = $this->getConversations()->assertStatus(200)->json('data.0.trainer');

        $this->assertEquals([$this->kimMinsu->id, '김민수'], [$trainer['id'], $trainer['name']]);
        $this->assertNotNull($trainer['deleted_at']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_회원을_조회할_수_있다()
    {
        $parkJiyoung = $this->createCenterUser($this->gangnam->id, '박지영');
        $conversation = $this->createConversation($parkJiyoung, $this->kimMinsu);
        $this->createMessage($conversation, $this->getLinkedUser($parkJiyoung));
        $parkJiyoung->delete();

        $centerUser = $this->actingAs($this->kimMinsu)->json('get', '/api/trainer/conversations')->assertStatus(200)->json('data.0.center_user');

        // 트레이너 경로에서는 회원 이름만 간다 (정해야할것 00-19)
        $this->assertEquals(['id' => $parkJiyoung->id, 'name' => '박지영'], $centerUser);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_대표를_조회할_수_있다()
    {
        $ownerUserConversation = $this->createOwnerUserConversation($this->leeJihoon);
        $this->createMessage($ownerUserConversation, $this->owner);
        $ownerTrainerConversation = $this->createOwnerTrainerConversation($this->kimMinsu);
        $this->createMessage($ownerTrainerConversation, $this->owner);

        $userOwner = $this->getConversations()->assertStatus(200)->json('data.0.owner');
        $trainerOwner = $this->actingAs($this->kimMinsu)->json('get', '/api/trainer/conversations')->assertStatus(200)->json('data.0.owner');

        $this->assertEquals([$this->owner->id, '박지훈'], [$userOwner['id'], $userOwner['name']]);
        $this->assertEquals([$this->owner->id, '박지훈'], [$trainerOwner['id'], $trainerOwner['name']]);
        // 회원, 트레이너에게 대표 연락처는 내려가지 않는다
        $this->assertArrayNotHasKey('contact', $userOwner);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_마지막_메시지를_조회할_수_있다()
    {
        $conversation = $this->createConversation($this->leeJihoon, $this->kimMinsu);
        $this->createMessage($conversation, $this->user, ['body' => '오늘 수업 너무 좋았어요! 감사합니다 🙏']);
        $latest = $this->createMessage($conversation, $this->kimMinsu, ['body' => '다음 수업 때 뵙겠습니다!']);

        $latestMessage = $this->getConversations()->assertStatus(200)->json('data.0.latest_message');

        $this->assertEquals([$latest->id, '다음 수업 때 뵙겠습니다!', 0], [$latestMessage['id'], $latestMessage['body'], $latestMessage['is_mine']]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_읽지_않은_수를_조회할_수_있다()
    {
        $conversation = $this->createConversation($this->leeJihoon, $this->kimMinsu);
        $this->createMessage($conversation, $this->user);
        $this->createMessage($conversation, $this->kimMinsu, ['read_at' => '2026-05-12 14:00:00']);
        $this->createMessage($conversation, $this->kimMinsu);
        $this->createMessage($conversation, $this->kimMinsu);

        // 상대가 보낸 읽지 않은 메시지만 센다. 같은 대화에서 회원은 2, 트레이너는 1 이다
        $this->assertEquals(2, $this->getConversations()->json('data.0.unread_count'));
        $this->assertEquals(1, $this->actingAs($this->kimMinsu)->json('get', '/api/trainer/conversations')->json('data.0.unread_count'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_차단_id를_조회할_수_있다()
    {
        $leeJiwon = $this->createTrainer('이지원', [$this->gangnam->id => CenterTrainerStatus::ACTIVE]);
        $blockedConversation = $this->createConversation($this->leeJihoon, $this->kimMinsu);
        $this->createMessage($blockedConversation, $this->kimMinsu);
        $conversation = $this->createConversation($this->leeJihoon, $leeJiwon);
        $this->createMessage($conversation, $leeJiwon);
        $block = Block::factory()->create(['user_id' => $this->user->id, 'trainer_id' => $this->kimMinsu->id]);
        // 다른 회원이 이지원을 차단한 행은 보지 않는다
        Block::factory()->create(['user_id' => $this->other->id, 'trainer_id' => $leeJiwon->id]);

        $rows = collect($this->getConversations()->assertStatus(200)->json('data'))->keyBy('id');

        $this->assertEquals($block->id, $rows[$blockedConversation->id]['block_id']);
        $this->assertNull($rows[$conversation->id]['block_id']);
        $this->assertEquals($block->id, $this->json('get', "/api/conversations/{$blockedConversation->id}")->json('data.block_id'));
        // 트레이너 경로에는 차단 상태를 넣지 않는다
        $this->assertArrayNotHasKey('block_id', $this->actingAs($this->kimMinsu)->json('get', '/api/trainer/conversations')->json('data.0'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_회원_대화_API를_쓸_수_없다()
    {
        // 트레이너 토큰(trainer 가드), 대표 토큰(owner 가드)은 회원 API 의 api 가드에서 통하지 않아 401 이다
        $this->actingAs($this->kimMinsu)->json('get', '/api/conversations')->assertStatus(401);
        $this->actingAs($this->owner)->json('get', '/api/conversations')->assertStatus(401)->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_대화_목록을_조회할_수_있다()
    {
        $parkJiyoung = $this->createCenterUser($this->gangnam->id, '박지영');
        $leeJiwon = $this->createTrainer('이지원', [$this->gangnam->id => CenterTrainerStatus::ACTIVE]);
        $kimMinsuConversation = $this->createConversation($this->leeJihoon, $this->kimMinsu);
        $this->createMessage($kimMinsuConversation, $this->kimMinsu, ['body' => '다음 수업 때 뵙겠습니다!']);
        $leeJiwonConversation = $this->createConversation($parkJiyoung, $leeJiwon);
        $ownerConversation = $this->createOwnerUserConversation($parkJiyoung);
        $seolleungConversation = $this->createConversation($this->createCenterUser($this->seolleung->id, '한지원'), $this->kimMinsu, center: $this->seolleung);
        $kimMinsuConversation->update(['created_at' => '2026-05-01 10:00:00']);
        $this->actingAs($this->admin, 'admin');

        $ids = fn (array $query) => collect($this->json('get', '/api/admin/conversations', $query)->assertStatus(200)->json('data'))->pluck('id')->all();

        $this->assertEquals([$seolleungConversation->id, $ownerConversation->id, $leeJiwonConversation->id, $kimMinsuConversation->id], $ids([]));
        $this->assertEquals([$seolleungConversation->id], $ids(['center_id' => $this->seolleung->id]));
        $this->assertEquals([$ownerConversation->id], $ids(['type' => ConversationType::OWNER_USER]));
        // 회원 이름이나 트레이너 이름
        $this->assertEquals([$ownerConversation->id, $leeJiwonConversation->id], $ids(['word' => '박지영']));
        $this->assertEquals([$seolleungConversation->id, $kimMinsuConversation->id], $ids(['word' => '김민수']));
        $this->assertEquals([$kimMinsuConversation->id], $ids(['started_at' => '2026-05-01', 'ended_at' => '2026-05-01']));
        $this->assertEquals($kimMinsuConversation->id, $ids(['order_by' => 'created_at', 'order_direction' => 'asc'])[0]);
        $this->assertEquals([$kimMinsuConversation->id, $leeJiwonConversation->id, $ownerConversation->id, $seolleungConversation->id], $ids(['order_by' => 'id', 'order_direction' => 'asc']));

        $row = collect($this->json('get', '/api/admin/conversations')->json('data'))->firstWhere('id', $kimMinsuConversation->id);
        $this->assertEquals(['스트롱핏 강남점', '이*훈', '김민수'], [$row['center']['name'], $row['center_user']['name'], $row['trainer']['name']]);
        $this->assertArrayNotHasKey('latest_message', $row);

        // 허용 컬럼이 아닌 정렬은 받지 않는다
        $this->json('get', '/api/admin/conversations', ['order_by' => 'trainer_id'])->assertStatus(422)->assertJsonValidationErrors('order_by');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_대화_상세에서_메시지_없이_메시지_수를_볼_수_있다()
    {
        $conversation = $this->createConversation($this->leeJihoon, $this->kimMinsu);
        $this->createMessage($conversation, $this->user, ['body' => '오늘 수업 너무 좋았어요! 감사합니다 🙏']);
        $this->createMessage($conversation, $this->kimMinsu, ['body' => '고생하셨어요 지훈님! 폼 많이 좋아졌어요 💪']);

        $data = $this->actingAs($this->admin, 'admin')->json('get', "/api/admin/conversations/{$conversation->id}")->assertStatus(200)->json('data');

        $this->assertEquals(['스트롱핏 강남점', '이*훈', '김민수'], [$data['center']['name'], $data['center_user']['name'], $data['trainer']['name']]);
        $this->assertArrayNotHasKey('messages', $data);
        $this->assertEquals(2, $data['message_count']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_관리자_대화_API를_쓸_수_없다()
    {
        $this->actingAs($this->user)->json('get', '/api/admin/conversations')->assertStatus(401)->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE);
        $this->actingAs($this->kimMinsu)->json('get', '/api/admin/conversations')->assertStatus(401)->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_공용_수정으로_대화와_메시지와_차단을_바꿀_수_없다()
    {
        /*
         * 대화 상대, 보낸 사람, 읽은 시각, 글, 차단은 회원, 트레이너, 대표와 서버가 정한 값이고 관리자는 대화를 읽기만 한다.
         * 공용 PATCH /api/admin/update 는 모델과 컬럼을 가리지 않아 막지 않으면 남의 대화로 옮기거나 읽음을 지울 수 있다
         */
        $parkJiyoung = $this->createCenterUser($this->gangnam->id, '박지영');
        $conversation = $this->createConversation($this->leeJihoon, $this->kimMinsu);
        $message = $this->createMessage($conversation, $this->kimMinsu, ['body' => '다음 수업 때 뵙겠습니다!', 'read_at' => '2026-05-12 14:00:00']);
        $block = Block::factory()->create(['user_id' => $this->user->id, 'trainer_id' => $this->kimMinsu->id]);
        $this->actingAs($this->admin, 'admin');

        $cases = [
            ["/api/admin/conversations/{$conversation->id}", ['center_user_id' => $parkJiyoung->id], '대화는 수정할 수 없습니다.'],
            ["/api/admin/conversations/{$conversation->id}", ['type' => ConversationType::OWNER_USER], '대화는 수정할 수 없습니다.'],
            ["/api/admin/messages/{$message->id}", ['read_at' => null], '메시지는 수정할 수 없습니다.'],
            ["/api/admin/messages/{$message->id}", ['body' => '바꾼 글'], '메시지는 수정할 수 없습니다.'],
            ["/api/admin/messages/{$message->id}", ['conversation_id' => $this->createConversation($parkJiyoung, $this->kimMinsu)->id], '메시지는 수정할 수 없습니다.'],
            ["/api/admin/blocks/{$block->id}", ['trainer_id' => $this->createTrainer('이지원', [$this->gangnam->id => CenterTrainerStatus::ACTIVE])->id], '차단은 수정할 수 없습니다.'],
        ];
        foreach ($cases as [$modelUrl, $fields, $failedMessage]) {
            $this->json('patch', '/api/admin/update', ['model_url' => $modelUrl, ...$fields])->assertStatus(403)->assertJsonPath('message', $failedMessage);
        }

        $this->assertEquals([$this->leeJihoon->id, ConversationType::USER_TRAINER], [$conversation->fresh()->center_user_id, $conversation->fresh()->type]);
        $this->assertEquals([$conversation->id, '다음 수업 때 뵙겠습니다!', '2026-05-12 14:00:00'], [$message->fresh()->conversation_id, $message->fresh()->body, $message->fresh()->read_at]);
        $this->assertEquals($this->kimMinsu->id, $block->fresh()->trainer_id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_공용_순서로_노출순서가_없는_대화와_메시지의_순서를_바꿀_수_없다()
    {
        $conversation = $this->createConversation($this->leeJihoon, $this->kimMinsu);
        $message = $this->createMessage($conversation, $this->kimMinsu);
        $this->actingAs($this->admin, 'admin');

        foreach (["/api/admin/conversations/{$conversation->id}", "/api/admin/messages/{$message->id}"] as $modelUrl) {
            $this->json('patch', '/api/admin/sequence', ['model_url' => $modelUrl, 'direction' => 'up'])
                ->assertStatus(403)
                ->assertJsonPath('message', '순서를 바꿀 수 없는 대상입니다.');
        }
    }
}
