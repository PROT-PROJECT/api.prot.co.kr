<?php

namespace Tests\Feature;

use App\Enums\CenterTrainerStatus;
use App\Enums\MessageType;
use App\Models\Block;
use App\Models\CenterUser;
use App\Models\Message;
use App\Models\Trainer;
use App\Models\TrainerBlock;
use App\Utils\Constants;
use App\Models\Lesson;
use App\Models\PtBooking;
use App\Models\PtTicket;
use Tests\BaseTestCase;
use Tests\Concerns\CreatesConversations;

/*
 * 12 메시지의 차단: 회원 채팅 설정의 차단 목록과 차단 해제, 대화 머리줄의 차단.
 * 트레이너앱 대화 머리줄의 회원 차단과 해제(사용자 지시 12-02)도 여기서 본다.
 * 차단한 동안 메시지를 보낼 수 없는 것은 MessagesTest, 대화의 block_id 는 ConversationsTest 도 본다
 */
class BlocksTest extends BaseTestCase
{
    use CreatesConversations;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpConversationPeople();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_차단한_트레이너_목록을_조회할_수_있다()
    {
        $jangInbeom = $this->createTrainer('장인범', [$this->gangnam->id => CenterTrainerStatus::ACTIVE]);
        $older = Block::factory()->create(['user_id' => $this->user->id, 'trainer_id' => $this->kimMinsu->id, 'created_at' => '2026-05-10 10:00:00']);
        $latest = Block::factory()->create(['user_id' => $this->user->id, 'trainer_id' => $jangInbeom->id, 'created_at' => '2026-05-11 10:00:00']);
        // 다른 회원의 차단은 보지 않는다
        Block::factory()->create(['user_id' => $this->other->id, 'trainer_id' => $this->kimMinsu->id]);

        // "트레이너 2명" 은 meta.total 이다
        $response = $this->json('get', '/api/blocks', ['per_page' => 1])->assertStatus(200)->assertJsonPath('meta.total', 2);

        $this->assertEquals([[$latest->id, '장인범']], collect($response->json('data'))->map(fn (array $block) => [$block['id'], $block['trainer']['name']])->all());
        $this->assertEquals([$older->id], collect($this->json('get', '/api/blocks', ['per_page' => 1, 'page' => 2])->json('data'))->pluck('id')->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_트레이너를_차단할_수_있다()
    {
        $conversation = $this->createConversation($this->leeJihoon, $this->kimMinsu);

        $data = $this->json('post', '/api/blocks', ['trainer_id' => $this->kimMinsu->id])->assertStatus(200)->json('data');

        $block = Block::query()->sole();
        $this->assertEquals([$this->user->id, $this->kimMinsu->id], [$block->user_id, $block->trainer_id]);
        $this->assertEquals([$block->id, '김민수'], [$data['id'], $data['trainer']['name']]);
        // 대화 머리줄이 차단 해제로 바뀐다
        $this->assertEquals($block->id, $this->json('get', "/api/conversations/{$conversation->id}")->json('data.block_id'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_트레이너가_아닌_사람을_차단할_수_없다()
    {
        // trainer_id 는 트레이너 표의 id 라 없는 id 와 탈퇴한 트레이너를 막는다
        $withdrawnTrainer = Trainer::factory()->create();
        $withdrawnTrainer->delete();

        foreach ([999999, $withdrawnTrainer->id] as $trainerId) {
            $this->json('post', '/api/blocks', ['trainer_id' => $trainerId])->assertStatus(403)->assertJsonPath('message', '트레이너만 차단할 수 있습니다.');
        }

        $this->assertEquals(0, Block::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_이미_차단한_트레이너를_다시_차단할_수_없다()
    {
        // 동시에 두 번 들어오는 경우는 unique (user_id, trainer_id) 가 하나만 남긴다. 테스트 DB 가 SQLite 라 동시 요청은 MySQL 에서 확인한다
        $this->json('post', '/api/blocks', ['trainer_id' => $this->kimMinsu->id])->assertStatus(200);
        $this->json('post', '/api/blocks', ['trainer_id' => $this->kimMinsu->id])->assertStatus(403)->assertJsonPath('message', '이미 차단한 트레이너입니다.');

        $this->assertEquals(1, Block::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원이_같은_차단을_겹쳐_보내면_하나만_남고_뒤_요청은_이미_차단했다는_문구를_받는다()
    {
        /*
         * 앞 요청이 이미 차단했는지 확인한 뒤 행을 넣기 전에 다른 요청이 같은 차단을 넣은 순서를 흉내 낸다 (넣기 직전에 같은 행을 끼워 넣는다).
         * unique (user_id, trainer_id) 위반을 500 이 아니라 failed 로 돌려준다. 실제 동시 요청은 SQLite 테스트 DB 로 재현되지 않는다
         */
        Block::creating(function (Block $block) {
            Block::query()->insert(['user_id' => $block->user_id, 'trainer_id' => $block->trainer_id, 'created_at' => now(), 'updated_at' => now()]);
        });

        $this->json('post', '/api/blocks', ['trainer_id' => $this->kimMinsu->id])->assertStatus(403)->assertJsonPath('message', '이미 차단한 트레이너입니다.');

        $this->assertEquals(1, Block::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_차단을_해제할_수_있다()
    {
        $conversation = $this->createConversation($this->leeJihoon, $this->kimMinsu);
        $block = Block::factory()->create(['user_id' => $this->user->id, 'trainer_id' => $this->kimMinsu->id]);

        $this->json('delete', "/api/blocks/{$block->id}")->assertStatus(200);

        $this->assertFalse(Block::query()->whereKey($block->id)->exists());
        $this->assertNull($this->json('get', "/api/conversations/{$conversation->id}")->json('data.block_id'));
        // 다시 메시지를 보낼 수 있다
        $this->json('post', "/api/conversations/{$conversation->id}/messages", ['type' => MessageType::TEXT, 'body' => '다시 연락드려요'])->assertStatus(200);
        $this->assertEquals(1, Message::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_다른_회원의_차단을_해제할_수_없다()
    {
        $block = Block::factory()->create(['user_id' => $this->other->id, 'trainer_id' => $this->kimMinsu->id]);

        $this->json('delete', "/api/blocks/{$block->id}")->assertStatus(403)->assertJsonPath('message', '내 차단 목록이 아닙니다.');

        $this->assertTrue(Block::query()->whereKey($block->id)->exists());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_차단한_트레이너를_조회할_수_있다()
    {
        Block::factory()->create(['user_id' => $this->user->id, 'trainer_id' => $this->kimMinsu->id]);
        $this->kimMinsu->delete();

        $trainer = $this->json('get', '/api/blocks')->assertStatus(200)->json('data.0.trainer');

        $this->assertEquals([$this->kimMinsu->id, '김민수'], [$trainer['id'], $trainer['name']]);
        $this->assertNotNull($trainer['deleted_at']);
        // 회원 경로에서 트레이너 연락처는 내려가지 않는다
        $this->assertArrayNotHasKey('contact', $trainer);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_차단_API를_쓸_수_없다()
    {
        // 트레이너 토큰(trainer 가드)은 회원 API 의 api 가드에서 통하지 않아 401 이다
        $this->actingAs($this->kimMinsu)->json('get', '/api/blocks')->assertStatus(401);
        $this->actingAs($this->kimMinsu)->json('post', '/api/blocks', ['trainer_id' => $this->kimMinsu->id])->assertStatus(401);

        // 대표 토큰도 owner 가드라 401 이다
        $this->actingAs($this->owner)->json('get', '/api/blocks')->assertStatus(401)->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE);
        $this->assertEquals(0, Block::query()->count());
    }

    // ─────────────────────────────────────────────────────────────
    // 트레이너가 회원을 차단 (사용자 지시 12-02 Apple 1.2 심사 대응)
    // ─────────────────────────────────────────────────────────────

    private function blockByTrainer(Trainer $trainer, CenterUser $centerUser)
    {
        return $this->actingAs($trainer)->json('post', '/api/trainer/blocks', ['center_user_id' => $centerUser->id]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_대화한_회원을_차단할_수_있다()
    {
        $conversation = $this->createConversation($this->leeJihoon, $this->kimMinsu);

        $data = $this->blockByTrainer($this->kimMinsu, $this->leeJihoon)->assertStatus(200)->json('data');

        // 차단은 명부 행이 아니라 그 명부 행의 회원 계정으로 남는다
        $block = TrainerBlock::query()->sole();
        $this->assertEquals([$this->kimMinsu->id, $this->user->id], [$block->trainer_id, $block->user_id]);
        $this->assertEquals($block->id, $data['id']);
        // 트레이너 경로라 회원 계정 id 는 내려가지 않는다
        $this->assertArrayNotHasKey('user_id', $data);
        // 대화 머리줄이 차단 해제로 바뀐다
        $this->json('get', "/api/trainer/conversations/{$conversation->id}")->assertStatus(200)->assertJsonPath('data.block_id', $block->id);
        // 회원이 한 차단(blocks)은 생기지 않는다
        $this->assertEquals(0, Block::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_대화하지_않은_회원을_차단할_수_없다()
    {
        // 대화가 없는 명부 행(같은 센터, 없는 id)과 다른 트레이너와만 대화한 회원은 같은 문구로 막는다
        $leeJiwon = $this->createTrainer('이지원', [$this->gangnam->id => CenterTrainerStatus::ACTIVE]);
        $parkJiyoung = $this->createCenterUser($this->gangnam->id, '박지영');
        $this->createConversation($parkJiyoung, $leeJiwon);

        foreach ([$parkJiyoung->id, $this->leeJihoon->id, 999999] as $centerUserId) {
            $this->actingAs($this->kimMinsu)->json('post', '/api/trainer/blocks', ['center_user_id' => $centerUserId])
                ->assertStatus(403)
                ->assertJsonPath('message', '대화한 회원만 차단할 수 있습니다.');
        }

        // 대표와의 대화는 회원과의 대화가 아니다
        $this->createOwnerTrainerConversation($this->kimMinsu);
        $this->createOwnerUserConversation($this->leeJihoon);
        $this->blockByTrainer($this->kimMinsu, $this->leeJihoon)->assertStatus(403)->assertJsonPath('message', '대화한 회원만 차단할 수 있습니다.');

        $this->assertEquals(0, TrainerBlock::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_앱에_연동되지_않은_회원을_차단할_수_없다()
    {
        // 대화를 연 뒤 명부 행의 앱 연결이 풀린 회원은 차단할 계정이 없다
        $unlinked = CenterUser::factory()->unlinked()->create(['center_id' => $this->gangnam->id]);
        $this->createConversation($unlinked, $this->kimMinsu);

        $this->blockByTrainer($this->kimMinsu, $unlinked)->assertStatus(403)->assertJsonPath('message', '앱에 연동되지 않은 회원입니다.');

        $this->assertEquals(0, TrainerBlock::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_명부에서_지워진_회원도_차단할_수_있다()
    {
        // 예전 센터 대화의 회원도 그 대화에 보낼 수 있어서(정해야할것 12-J) 지운 명부 행의 회원도 차단한다
        $conversation = $this->createConversation($this->leeJihoon, $this->kimMinsu);
        $this->leeJihoon->delete();

        $this->blockByTrainer($this->kimMinsu, $this->leeJihoon)->assertStatus(200);

        $this->assertEquals($this->user->id, TrainerBlock::query()->sole()->user_id);
        $this->assertNotNull($this->json('get', "/api/trainer/conversations/{$conversation->id}")->json('data.block_id'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_이미_차단한_회원을_다시_차단할_수_없다()
    {
        // 같은 회원 계정의 다른 센터 명부 행으로 다시 차단해도 이미 차단한 회원이다. 동시 요청은 unique (trainer_id, user_id) 가 하나만 남긴다 (MySQL 에서 확인)
        $this->createConversation($this->leeJihoon, $this->kimMinsu);
        $seolleungCenterUser = CenterUser::factory()->create(['center_id' => $this->seolleung->id, 'user_id' => $this->user->id]);
        $this->createConversation($seolleungCenterUser, $this->kimMinsu, center: $this->seolleung);

        $this->blockByTrainer($this->kimMinsu, $this->leeJihoon)->assertStatus(200);
        $this->blockByTrainer($this->kimMinsu, $this->leeJihoon)->assertStatus(403)->assertJsonPath('message', '이미 차단한 회원입니다.');
        $this->blockByTrainer($this->kimMinsu, $seolleungCenterUser)->assertStatus(403)->assertJsonPath('message', '이미 차단한 회원입니다.');

        $this->assertEquals(1, TrainerBlock::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너가_같은_차단을_겹쳐_보내면_하나만_남고_뒤_요청은_이미_차단했다는_문구를_받는다()
    {
        // 회원 차단과 같이 넣기 직전에 같은 행을 끼워 넣어 확인과 넣기 사이에 다른 요청이 들어온 순서를 흉내 낸다. 실제 동시 요청은 SQLite 테스트 DB 로 재현되지 않는다
        $this->createConversation($this->leeJihoon, $this->kimMinsu);
        TrainerBlock::creating(function (TrainerBlock $block) {
            TrainerBlock::query()->insert(['trainer_id' => $block->trainer_id, 'user_id' => $block->user_id, 'created_at' => now(), 'updated_at' => now()]);
        });

        $this->blockByTrainer($this->kimMinsu, $this->leeJihoon)->assertStatus(403)->assertJsonPath('message', '이미 차단한 회원입니다.');

        $this->assertEquals(1, TrainerBlock::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_차단을_해제할_수_있다()
    {
        $conversation = $this->createConversation($this->leeJihoon, $this->kimMinsu);
        $block = TrainerBlock::factory()->create(['trainer_id' => $this->kimMinsu->id, 'user_id' => $this->user->id]);

        $this->actingAs($this->kimMinsu)->json('delete', "/api/trainer/blocks/{$block->id}")->assertStatus(200);

        $this->assertFalse(TrainerBlock::query()->whereKey($block->id)->exists());
        $this->assertNull($this->json('get', "/api/trainer/conversations/{$conversation->id}")->json('data.block_id'));
        // 다시 메시지를 보낼 수 있다
        $this->json('post', "/api/trainer/conversations/{$conversation->id}/messages", ['type' => MessageType::TEXT, 'body' => '다시 연락드려요'])->assertStatus(200);
        $this->assertEquals(1, Message::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_다른_트레이너의_차단을_해제할_수_없다()
    {
        $leeJiwon = $this->createTrainer('이지원', [$this->gangnam->id => CenterTrainerStatus::ACTIVE]);
        $block = TrainerBlock::factory()->create(['trainer_id' => $leeJiwon->id, 'user_id' => $this->user->id]);

        $this->actingAs($this->kimMinsu)->json('delete', "/api/trainer/blocks/{$block->id}")->assertStatus(403)->assertJsonPath('message', '내 차단 목록이 아닙니다.');

        $this->assertTrue(TrainerBlock::query()->whereKey($block->id)->exists());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_트레이너가_한_차단_id를_조회할_수_있다()
    {
        $conversation = $this->createConversation($this->leeJihoon, $this->kimMinsu);
        $ownerConversation = $this->createOwnerTrainerConversation($this->kimMinsu);
        // 다른 트레이너가 이 회원을 차단한 행과 회원이 김민수를 차단한 행은 김민수의 block_id 가 아니다
        $leeJiwon = $this->createTrainer('이지원', [$this->gangnam->id => CenterTrainerStatus::ACTIVE]);
        TrainerBlock::factory()->create(['trainer_id' => $leeJiwon->id, 'user_id' => $this->user->id]);
        Block::factory()->create(['user_id' => $this->user->id, 'trainer_id' => $this->kimMinsu->id]);

        $this->actingAs($this->kimMinsu);
        $this->json('get', "/api/trainer/conversations/{$conversation->id}")->assertStatus(200)->assertJsonPath('data.block_id', null);
        // 대표와의 대화에는 차단이 없어 block_id 를 넣지 않는다
        $this->assertArrayNotHasKey('block_id', $this->json('get', "/api/trainer/conversations/{$ownerConversation->id}")->assertStatus(200)->json('data'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원과_대표는_트레이너_차단_API를_쓸_수_없다()
    {
        // 회원 토큰(api 가드), 대표 토큰(owner 가드)은 trainer 가드에서 통하지 않아 401 이다
        $this->createConversation($this->leeJihoon, $this->kimMinsu);

        $this->actingAs($this->user)->json('post', '/api/trainer/blocks', ['center_user_id' => $this->leeJihoon->id])->assertStatus(401);
        $this->actingAs($this->owner)->json('post', '/api/trainer/blocks', ['center_user_id' => $this->leeJihoon->id])->assertStatus(401)->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE);

        $this->assertEquals(0, TrainerBlock::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_차단한_회원_목록을_조회할_수_있다()
    {
        $this->createConversation($this->leeJihoon, $this->kimMinsu);
        $block = TrainerBlock::factory()->create(['trainer_id' => $this->kimMinsu->id, 'user_id' => $this->user->id]);
        TrainerBlock::factory()->create(['user_id' => $this->other->id]);

        $data = $this->actingAs($this->kimMinsu)->json('get', '/api/trainer/blocks')->assertStatus(200)->json('data');

        $this->assertEquals([[$block->id, '이지훈']], array_map(fn (array $row) => [$row['id'], $row['name']], $data));
        $this->assertArrayNotHasKey('user_id', $data[0]);
    }


    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_볼_수_없고_이력도_없는_트레이너는_차단할_수_없다()
    {
        $leeJiwon = $this->createTrainer('이지원', [$this->seolleung->id => CenterTrainerStatus::ACTIVE]);
        // 다른 회원의 대화는 내 이력이 아니다
        $this->createConversation(CenterUser::factory()->create(['center_id' => $this->seolleung->id]), $leeJiwon, center: $this->seolleung);

        // 없는 트레이너와 같은 문구다
        foreach ([$leeJiwon->id, 999999] as $trainerId) {
            $this->json('post', '/api/blocks', ['trainer_id' => $trainerId])
                ->assertStatus(403)
                ->assertJsonPath('message', '트레이너만 차단할 수 있습니다.');
        }

        $this->assertEquals(0, Block::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_지금은_볼_수_없어도_대화나_수업이나_신청이_있었던_트레이너를_차단할_수_있다()
    {
        // 지금 센터가 아닌 센터의 지워진 명부 행에 남은 이력
        $former = CenterUser::factory()->create(['center_id' => $this->seolleung->id, 'user_id' => $this->user->id]);
        [$talked, $taught, $booked] = array_map(
            fn (string $name) => $this->createTrainer($name, [$this->seolleung->id => CenterTrainerStatus::RESIGNED]),
            ['최대화', '정수업', '한신청'],
        );
        $this->createConversation($former, $talked, center: $this->seolleung);
        Lesson::factory()->completed()->create(['pt_ticket_id' => PtTicket::factory()->create(['center_user_id' => $former->id, 'trainer_id' => $taught->id])->id]);
        PtBooking::factory()->rejected()->create(['center_user_id' => $former->id, 'trainer_id' => $booked->id]);
        $former->delete();

        foreach ([$talked, $taught, $booked] as $trainer) {
            $this->json('post', '/api/blocks', ['trainer_id' => $trainer->id])->assertStatus(200);
        }

        $this->assertEquals(3, Block::query()->where('user_id', $this->user->id)->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 명부에서_지워진_회원은_그_헬스장_트레이너를_이력이_있을_때만_차단할_수_있다()
    {
        $this->leeJihoon->delete();

        $this->json('post', '/api/blocks', ['trainer_id' => $this->kimMinsu->id])
            ->assertStatus(403)
            ->assertJsonPath('message', '트레이너만 차단할 수 있습니다.');

        $this->createConversation($this->leeJihoon, $this->kimMinsu);
        $this->json('post', '/api/blocks', ['trainer_id' => $this->kimMinsu->id])->assertStatus(200);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 지점_제공_동의를_철회해_끊긴_명부의_이력도_차단에_쓴다()
    {
        $withdrawn = CenterUser::factory()->create(['center_id' => $this->seolleung->id, 'user_id' => null, 'withdrawn_user_id' => $this->user->id]);
        $former = $this->createTrainer('최대화', [$this->seolleung->id => CenterTrainerStatus::RESIGNED]);
        $this->createConversation($withdrawn, $former, center: $this->seolleung);

        $this->json('post', '/api/blocks', ['trainer_id' => $former->id])->assertStatus(200);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 차단_목록은_퇴사한_지점의_명부_이름을_쓰지_않는다()
    {
        $this->user->update(['name' => '계정이름']);
        $this->createConversation($this->leeJihoon, $this->kimMinsu);
        $this->leeJihoon->update(['name' => '명부이름']);
        $this->actingAs($this->kimMinsu)->json('post', '/api/trainer/blocks', ['center_user_id' => $this->leeJihoon->id])->assertStatus(200);
        $this->actingAs($this->kimMinsu)->json('get', '/api/trainer/blocks')->assertJsonPath('data.0.name', '명부이름');

        $this->kimMinsu->centerTrainers()->where('center_id', $this->gangnam->id)->update(['status' => \App\Enums\CenterTrainerStatus::RESIGNED]);

        $this->actingAs($this->kimMinsu)->json('get', '/api/trainer/blocks')->assertJsonPath('data.0.name', '계정이름');
    }
}
