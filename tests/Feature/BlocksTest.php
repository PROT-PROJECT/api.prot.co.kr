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
use Tests\BaseTestCase;
use Tests\Concerns\CreatesConversations;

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
        Block::factory()->create(['user_id' => $this->other->id, 'trainer_id' => $this->kimMinsu->id]);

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
        $this->assertEquals($block->id, $this->json('get', "/api/conversations/{$conversation->id}")->json('data.block_id'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_트레이너가_아닌_사람을_차단할_수_없다()
    {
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
        $this->json('post', '/api/blocks', ['trainer_id' => $this->kimMinsu->id])->assertStatus(200);
        $this->json('post', '/api/blocks', ['trainer_id' => $this->kimMinsu->id])->assertStatus(403)->assertJsonPath('message', '이미 차단한 트레이너입니다.');

        $this->assertEquals(1, Block::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원이_같은_차단을_겹쳐_보내면_하나만_남고_뒤_요청은_이미_차단했다는_문구를_받는다()
    {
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
        $this->assertArrayNotHasKey('contact', $trainer);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_차단_API를_쓸_수_없다()
    {
        $this->actingAs($this->kimMinsu)->json('get', '/api/blocks')->assertStatus(401);
        $this->actingAs($this->kimMinsu)->json('post', '/api/blocks', ['trainer_id' => $this->kimMinsu->id])->assertStatus(401);

        $this->actingAs($this->owner)->json('get', '/api/blocks')->assertStatus(401)->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE);
        $this->assertEquals(0, Block::query()->count());
    }

    private function blockByTrainer(Trainer $trainer, CenterUser $centerUser)
    {
        return $this->actingAs($trainer)->json('post', '/api/trainer/blocks', ['center_user_id' => $centerUser->id]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_대화한_회원을_차단할_수_있다()
    {
        $conversation = $this->createConversation($this->leeJihoon, $this->kimMinsu);

        $data = $this->blockByTrainer($this->kimMinsu, $this->leeJihoon)->assertStatus(200)->json('data');

        $block = TrainerBlock::query()->sole();
        $this->assertEquals([$this->kimMinsu->id, $this->user->id], [$block->trainer_id, $block->user_id]);
        $this->assertEquals($block->id, $data['id']);
        $this->assertArrayNotHasKey('user_id', $data);
        $this->json('get', "/api/trainer/conversations/{$conversation->id}")->assertStatus(200)->assertJsonPath('data.block_id', $block->id);
        $this->assertEquals(0, Block::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_대화하지_않은_회원을_차단할_수_없다()
    {
        $leeJiwon = $this->createTrainer('이지원', [$this->gangnam->id => CenterTrainerStatus::ACTIVE]);
        $parkJiyoung = $this->createCenterUser($this->gangnam->id, '박지영');
        $this->createConversation($parkJiyoung, $leeJiwon);

        foreach ([$parkJiyoung->id, $this->leeJihoon->id, 999999] as $centerUserId) {
            $this->actingAs($this->kimMinsu)->json('post', '/api/trainer/blocks', ['center_user_id' => $centerUserId])
                ->assertStatus(403)
                ->assertJsonPath('message', '대화한 회원만 차단할 수 있습니다.');
        }

        $this->createOwnerTrainerConversation($this->kimMinsu);
        $this->createOwnerUserConversation($this->leeJihoon);
        $this->blockByTrainer($this->kimMinsu, $this->leeJihoon)->assertStatus(403)->assertJsonPath('message', '대화한 회원만 차단할 수 있습니다.');

        $this->assertEquals(0, TrainerBlock::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_앱에_연동되지_않은_회원을_차단할_수_없다()
    {
        $unlinked = CenterUser::factory()->unlinked()->create(['center_id' => $this->gangnam->id]);
        $this->createConversation($unlinked, $this->kimMinsu);

        $this->blockByTrainer($this->kimMinsu, $unlinked)->assertStatus(403)->assertJsonPath('message', '앱에 연동되지 않은 회원입니다.');

        $this->assertEquals(0, TrainerBlock::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_명부에서_지워진_회원도_차단할_수_있다()
    {
        $conversation = $this->createConversation($this->leeJihoon, $this->kimMinsu);
        $this->leeJihoon->delete();

        $this->blockByTrainer($this->kimMinsu, $this->leeJihoon)->assertStatus(200);

        $this->assertEquals($this->user->id, TrainerBlock::query()->sole()->user_id);
        $this->assertNotNull($this->json('get', "/api/trainer/conversations/{$conversation->id}")->json('data.block_id'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_이미_차단한_회원을_다시_차단할_수_없다()
    {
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
        $leeJiwon = $this->createTrainer('이지원', [$this->gangnam->id => CenterTrainerStatus::ACTIVE]);
        TrainerBlock::factory()->create(['trainer_id' => $leeJiwon->id, 'user_id' => $this->user->id]);
        Block::factory()->create(['user_id' => $this->user->id, 'trainer_id' => $this->kimMinsu->id]);

        $this->actingAs($this->kimMinsu);
        $this->json('get', "/api/trainer/conversations/{$conversation->id}")->assertStatus(200)->assertJsonPath('data.block_id', null);
        $this->assertArrayNotHasKey('block_id', $this->json('get', "/api/trainer/conversations/{$ownerConversation->id}")->assertStatus(200)->json('data'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원과_대표는_트레이너_차단_API를_쓸_수_없다()
    {
        $this->createConversation($this->leeJihoon, $this->kimMinsu);

        $this->actingAs($this->user)->json('post', '/api/trainer/blocks', ['center_user_id' => $this->leeJihoon->id])->assertStatus(401);
        $this->actingAs($this->owner)->json('post', '/api/trainer/blocks', ['center_user_id' => $this->leeJihoon->id])->assertStatus(401)->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE);

        $this->assertEquals(0, TrainerBlock::query()->count());
    }
}
