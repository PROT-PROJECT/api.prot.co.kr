<?php

namespace Tests\Feature;

use App\Models\TrainerUser;
use App\Enums\TrainerUserSource;
use App\Enums\CenterTrainerStatus;
use App\Enums\ConversationType;
use App\Models\Center;
use App\Models\CenterTrainer;
use App\Models\CenterUser;
use App\Models\Conversation;
use App\Models\Owner;
use App\Models\PtProduct;
use App\Models\Trainer;
use Tests\BaseTestCase;
use Tests\Concerns\CreatesTrainers;

/*
 * 00 공통 규칙 지금 센터. 회원, 트레이너, 대표 API 는 화면이 보낸 센터(요청 헤더 X-Center-Id)로 일하고, 보내지 않으면 계정에 저장된 지금 센터로 일한다.
 * 다른 탭이나 다른 기기에서 지금 센터를 역삼점으로 바꾼 뒤, 강남점을 보던 화면이 강남점을 보내는 상황으로 확인한다
 */
class CurrentCenterTest extends BaseTestCase
{
    use CreatesTrainers;

    private Owner $owner;

    private Center $gangnam;

    private Center $yeoksam;

    private Center $seolleung;

    private Trainer $kimMinsu;

    private Trainer $parkJungho;

    protected function setUp(): void
    {
        parent::setUp();

        // 대표 박지훈의 강남점, 역삼점과 다른 대표의 짐무드 선릉점. 다른 탭에서 지금 센터를 역삼점으로 바꿨다
        $this->owner = Owner::factory()->create(['name' => '박지훈']);
        $this->gangnam = Center::factory()->create(['owner_id' => $this->owner->id, 'name' => '스트롱핏 강남점', 'beacon_major' => 1]);
        $this->yeoksam = Center::factory()->create(['owner_id' => $this->owner->id, 'name' => '스트롱핏 역삼점', 'beacon_major' => 2]);
        $this->owner->update(['center_id' => $this->yeoksam->id]);

        $otherOwner = Owner::factory()->create();
        $this->seolleung = Center::factory()->create(['owner_id' => $otherOwner->id, 'name' => '짐무드 선릉점']);
        $otherOwner->update(['center_id' => $this->seolleung->id]);

        // 김민수는 강남점과 역삼점에서 일하고 다른 기기에서 지금 센터를 역삼점으로 바꿨다. 박정호는 강남점에서만 일한다
        $this->kimMinsu = $this->createTrainer('김민수', [$this->yeoksam->id => CenterTrainerStatus::ACTIVE, $this->gangnam->id => CenterTrainerStatus::ACTIVE]);
        $this->parkJungho = $this->createTrainer('박정호', [$this->gangnam->id => CenterTrainerStatus::ACTIVE]);

        // 회원 이지훈은 강남점과 역삼점 명부에 이어져 있고 다른 기기에서 지금 센터를 역삼점으로 바꿨다
        CenterUser::factory()->create(['center_id' => $this->gangnam->id, 'user_id' => $this->user->id, 'name' => '이지훈']);
        CenterUser::factory()->create(['center_id' => $this->yeoksam->id, 'user_id' => $this->user->id, 'name' => '이지훈']);
        $this->user->update(['name' => '이지훈', 'center_id' => $this->yeoksam->id]);
    }

    private function centerHeader(Center|string $center): array
    {
        return [Center::REQUEST_HEADER => $center instanceof Center ? (string) $center->id : $center];
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_화면이_보낸_센터의_헬스장_정보를_고친다()
    {
        $this->actingAs($this->owner)
            ->json('patch', '/api/owner/center', ['name' => '스트롱핏 강남 본점', 'address' => '서울 강남구 테헤란로 123, 5층'], $this->centerHeader($this->gangnam))
            ->assertStatus(200)
            ->assertJsonPath('data.id', $this->gangnam->id);

        $this->assertEquals('스트롱핏 강남 본점', $this->gangnam->fresh()->name);
        $this->assertEquals('스트롱핏 역삼점', $this->yeoksam->fresh()->name);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_내_지점이_아닌_센터를_보내면_대표_API_를_쓸_수_없다()
    {
        foreach ([$this->seolleung, 'abc', '0'] as $center) {
            $this->actingAs($this->owner)
                ->json('patch', '/api/owner/center', ['name' => '스트롱핏 강남 본점', 'address' => '서울 강남구 테헤란로 123, 5층'], $this->centerHeader($center))
                ->assertStatus(403)
                ->assertJsonPath('message', Center::NOT_SELECTED_MESSAGE);

            $this->json('get', '/api/owner/center', [], $this->centerHeader($center))
                ->assertStatus(403)
                ->assertJsonPath('message', Center::NOT_SELECTED_MESSAGE);
        }

        $this->assertEquals('짐무드 선릉점', $this->seolleung->fresh()->name);
        $this->assertEquals('스트롱핏 역삼점', $this->yeoksam->fresh()->name);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_센터를_보내지_않으면_저장된_지금_센터로_일한다()
    {
        $this->actingAs($this->owner)
            ->json('get', '/api/owner/center')
            ->assertStatus(200)
            ->assertJsonPath('data.id', $this->yeoksam->id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_화면이_보낸_센터의_대화에_참여한다()
    {
        $conversation = Conversation::factory()->create([
            'center_id' => $this->gangnam->id,
            'type' => ConversationType::OWNER_TRAINER,
            'center_user_id' => null,
            'trainer_id' => $this->parkJungho->id,
        ]);

        $this->actingAs($this->owner)
            ->json('get', "/api/owner/conversations/{$conversation->id}/messages", [], $this->centerHeader($this->gangnam))
            ->assertStatus(200);

        $this->json('get', "/api/owner/conversations/{$conversation->id}/messages", [], $this->centerHeader($this->yeoksam))
            ->assertStatus(403)
            ->assertJsonPath('message', Conversation::NOT_PARTICIPANT_MESSAGE);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표_내_정보는_화면이_보낸_센터를_쓸_수_있으면_그_센터를_지금_센터로_돌려준다()
    {
        $this->actingAs($this->owner)
            ->json('get', '/api/owner/owners/me', [], $this->centerHeader($this->gangnam))
            ->assertStatus(200)
            ->assertJsonPath('data.center_id', $this->gangnam->id)
            ->assertJsonPath('data.center.id', $this->gangnam->id)
            ->assertJsonPath('data.center.name', '스트롱핏 강남점');

        // 쓸 수 없는 센터를 보내면 저장된 지금 센터를 돌려줘 화면이 그 센터로 옮겨 간다
        $this->json('get', '/api/owner/owners/me', [], $this->centerHeader($this->seolleung))
            ->assertStatus(200)
            ->assertJsonPath('data.center_id', $this->yeoksam->id)
            ->assertJsonPath('data.center.id', $this->yeoksam->id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표가_지금_센터를_바꾸면_화면이_보낸_센터_대신_고른_센터를_돌려준다()
    {
        $this->actingAs($this->owner)
            ->json('patch', "/api/owner/centers/{$this->gangnam->id}/select", [], $this->centerHeader($this->yeoksam))
            ->assertStatus(200)
            ->assertJsonPath('data.center_id', $this->gangnam->id)
            ->assertJsonPath('data.center.id', $this->gangnam->id);

        $this->assertEquals($this->gangnam->id, $this->owner->fresh()->center_id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표가_로그인하면_화면이_보낸_예전_센터_대신_들어온_지점을_돌려준다()
    {
        // 브라우저에 강남점을 보던 내 정보가 남은 채로 역삼점 코드로 다시 로그인한다
        $this->logout();

        $this->json('post', '/api/owner/sign-in', ['code' => $this->yeoksam->code, 'password' => '1234'], $this->centerHeader($this->gangnam))
            ->assertStatus(200)
            ->assertJsonPath('data.owner.center_id', $this->yeoksam->id)
            ->assertJsonPath('data.owner.center.id', $this->yeoksam->id);

        $this->assertEquals($this->yeoksam->id, $this->owner->fresh()->center_id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_지운_내_지점을_보내면_그_지점_대화에_참여하지_않는다()
    {
        $conversation = Conversation::factory()->create([
            'center_id' => $this->gangnam->id,
            'type' => ConversationType::OWNER_TRAINER,
            'center_user_id' => null,
            'trainer_id' => $this->parkJungho->id,
        ]);
        $this->gangnam->delete();

        $this->actingAs($this->owner)
            ->json('get', "/api/owner/conversations/{$conversation->id}/messages", [], $this->centerHeader($this->gangnam))
            ->assertStatus(403)
            ->assertJsonPath('message', Conversation::NOT_PARTICIPANT_MESSAGE);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_화면이_보낸_센터에_PT_상품을_등록한다()
    {
        $form = ['name' => 'PT 15회', 'subtitle' => '여름맞이 몸만들기', 'lesson_count' => 15, 'lesson_minutes' => 60, 'price' => 800000, 'valid_months' => 6];

        $this->actingAs($this->kimMinsu)
            ->json('post', '/api/trainer/pt-products', $form, $this->centerHeader($this->gangnam))
            ->assertStatus(200);

        $this->assertEquals(1, PtProduct::query()->where('trainer_id', $this->kimMinsu->id)->where('center_id', $this->gangnam->id)->count());
        $this->assertEquals(0, PtProduct::query()->where('trainer_id', $this->kimMinsu->id)->where('center_id', $this->yeoksam->id)->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_근무하지_않는_센터를_보내면_트레이너_API_를_쓸_수_없다()
    {
        $form = ['name' => 'PT 15회', 'subtitle' => '여름맞이 몸만들기', 'lesson_count' => 15, 'lesson_minutes' => 60, 'price' => 800000, 'valid_months' => 6];

        // 짐무드 선릉점은 근무하지 않는 센터, 강남점은 박정호가 퇴사 처리된 센터다
        CenterTrainer::query()->where('trainer_id', $this->parkJungho->id)->update(['status' => CenterTrainerStatus::RESIGNED]);

        $this->actingAs($this->kimMinsu)
            ->json('post', '/api/trainer/pt-products', $form, $this->centerHeader($this->seolleung))
            ->assertStatus(403)
            ->assertJsonPath('message', Center::NOT_SELECTED_MESSAGE);

        $this->actingAs($this->parkJungho)
            ->json('post', '/api/trainer/pt-products', $form, $this->centerHeader($this->gangnam))
            ->assertStatus(403)
            ->assertJsonPath('message', Center::NOT_SELECTED_MESSAGE);

        $this->assertEquals(0, PtProduct::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너_내_정보는_화면이_보낸_센터를_쓸_수_있으면_그_센터를_지금_센터로_돌려준다()
    {
        $this->actingAs($this->kimMinsu)
            ->json('get', '/api/trainer/trainers/me', [], $this->centerHeader($this->gangnam))
            ->assertStatus(200)
            ->assertJsonPath('data.center_id', $this->gangnam->id)
            ->assertJsonPath('data.center.id', $this->gangnam->id);

        // 보던 센터에서 퇴사 처리되면 저장된 지금 센터를 돌려줘 앱이 그 센터로 옮겨 간다
        CenterTrainer::query()->where('trainer_id', $this->kimMinsu->id)->where('center_id', $this->gangnam->id)->update(['status' => CenterTrainerStatus::RESIGNED]);

        $this->json('get', '/api/trainer/trainers/me', [], $this->centerHeader($this->gangnam))
            ->assertStatus(200)
            ->assertJsonPath('data.center_id', $this->yeoksam->id)
            ->assertJsonPath('data.center.id', $this->yeoksam->id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너가_지금_센터를_바꾸면_화면이_보낸_센터_대신_고른_센터를_돌려준다()
    {
        $this->actingAs($this->kimMinsu)
            ->json('patch', "/api/trainer/centers/{$this->gangnam->id}/select", [], $this->centerHeader($this->yeoksam))
            ->assertStatus(200)
            ->assertJsonPath('data.center_id', $this->gangnam->id)
            ->assertJsonPath('data.center.id', $this->gangnam->id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너_내_프로필의_지금_소속센터는_화면이_보낸_센터다()
    {
        $centers = collect($this->actingAs($this->kimMinsu)
            ->json('get', '/api/trainer/profile', [], $this->centerHeader($this->gangnam))
            ->assertStatus(200)
            ->json('data.centers'));

        $this->assertEquals(1, $centers->firstWhere('center_id', $this->gangnam->id)['is_current']);
        $this->assertEquals(0, $centers->firstWhere('center_id', $this->yeoksam->id)['is_current']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_화면이_보낸_센터의_트레이너와_대화를_시작한다()
    {
        TrainerUser::query()->create(['trainer_id' => $this->parkJungho->id, 'center_user_id' => CenterUser::query()->where('user_id', $this->user->id)->where('center_id', $this->gangnam->id)->sole()->id, 'source' => TrainerUserSource::CODE]);

        $conversationId = $this->actingAs($this->user)
            ->json('post', '/api/conversations', ['trainer_id' => $this->parkJungho->id], $this->centerHeader($this->gangnam))
            ->assertStatus(200)
            ->json('data.id');

        $this->assertEquals($this->gangnam->id, Conversation::query()->findOrFail($conversationId)->center_id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_이어진_명부_행이_없는_센터를_보내면_회원_API_를_쓸_수_없다()
    {
        // 짐무드 선릉점은 명부 행이 없는 센터, 강남점은 대표가 명부 행을 지운 센터다
        $this->actingAs($this->user)
            ->json('post', '/api/conversations', ['trainer_id' => $this->parkJungho->id], $this->centerHeader($this->seolleung))
            ->assertStatus(403)
            ->assertJsonPath('message', Center::NOT_SELECTED_MESSAGE);

        CenterUser::query()->where('center_id', $this->gangnam->id)->delete();

        $this->json('post', '/api/conversations', ['trainer_id' => $this->parkJungho->id], $this->centerHeader($this->gangnam))
            ->assertStatus(403)
            ->assertJsonPath('message', Center::NOT_SELECTED_MESSAGE);

        $this->assertEquals(0, Conversation::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원_내_정보는_화면이_보낸_센터를_쓸_수_있으면_그_센터를_지금_센터로_돌려준다()
    {
        $this->actingAs($this->user)
            ->json('get', '/api/users/me', [], $this->centerHeader($this->gangnam))
            ->assertStatus(200)
            ->assertJsonPath('data.center_id', $this->gangnam->id)
            ->assertJsonPath('data.center.id', $this->gangnam->id);

        $this->json('get', '/api/users/me', [], $this->centerHeader($this->seolleung))
            ->assertStatus(200)
            ->assertJsonPath('data.center_id', $this->yeoksam->id)
            ->assertJsonPath('data.center.id', $this->yeoksam->id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원이_헬스장을_바꾸면_화면이_보낸_센터_대신_고른_센터를_돌려준다()
    {
        $this->actingAs($this->user)
            ->json('post', '/api/center-users', ['center_id' => $this->gangnam->id], $this->centerHeader($this->yeoksam))
            ->assertStatus(200)
            ->assertJsonPath('data.user.center_id', $this->gangnam->id)
            ->assertJsonPath('data.user.center.id', $this->gangnam->id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_화면이_보낸_센터의_비콘_번호를_받는다()
    {
        $this->actingAs($this->user)
            ->json('get', "/api/centers/{$this->gangnam->id}", [], $this->centerHeader($this->gangnam))
            ->assertStatus(200)
            ->assertJsonPath('data.beacon_major', 1);

        $this->assertArrayNotHasKey('beacon_major', $this->json('get', "/api/centers/{$this->yeoksam->id}", [], $this->centerHeader($this->gangnam))
            ->assertStatus(200)
            ->json('data'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원_내_정보는_쓸_수_없는_센터를_보내면_저장된_지금_센터의_비콘_번호를_준다()
    {
        $this->actingAs($this->user)
            ->json('get', '/api/users/me', [], $this->centerHeader($this->seolleung))
            ->assertStatus(200)
            ->assertJsonPath('data.center.id', $this->yeoksam->id)
            ->assertJsonPath('data.center.beacon_major', 2);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원_문의할_헬스장_목록은_화면이_보낸_센터가_먼저다()
    {
        $this->actingAs($this->user)
            ->json('get', '/api/inquiries/centers', [], $this->centerHeader($this->gangnam))
            ->assertStatus(200)
            ->assertJsonPath('data.0.id', $this->gangnam->id);
    }
}
