<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Event;
use Illuminate\Database\Events\TransactionBeginning;
use App\Enums\CenterTrainerStatus;
use App\Enums\LessonStatus;
use App\Enums\PaymentStatus;
use App\Enums\PtBookingStatus;
use App\Models\Admin;
use App\Models\Center;
use App\Models\CenterUser;
use App\Models\CenterTrainer;
use App\Models\Lesson;
use App\Models\Owner;
use App\Models\Payment;
use App\Models\PtBooking;
use App\Models\PtProduct;
use App\Models\PtTicket;
use App\Models\Trainer;
use App\Models\TrainerUser;
use App\Models\User;
use App\Utils\Constants;
use Carbon\Carbon;
use Illuminate\Database\UniqueConstraintViolationException;
use Tests\BaseTestCase;

/*
 * 02 센터와 소속: 트레이너 근무 센터(목록, 코드와 검색으로 추가, 삭제, 지금 센터 바꾸기)와 관리자 트레이너 소속 API.
 * 11 회원과 트레이너 관리: 대표 트레이너 관리 (숫자 카드, 트레이너 표, 정보와 상태 수정, 삭제)
 */
class CenterTrainersTest extends BaseTestCase
{
    private Center $gangnam;

    private Center $yeoksam;

    private Center $seolleung;

    private Trainer $trainer;

    private CenterTrainer $gangnamCenterTrainer;

    private CenterTrainer $seolleungCenterTrainer;

    protected function setUp(): void
    {
        parent::setUp();

        $owner = Owner::factory()->create();
        $this->gangnam = Center::factory()->create(['owner_id' => $owner->id, 'name' => '스트롱핏 강남점', 'code' => 'KS482']);
        $this->yeoksam = Center::factory()->create(['owner_id' => $owner->id, 'name' => '스트롱핏 역삼점', 'code' => 'YS728']);
        $this->seolleung = Center::factory()->create(['name' => '짐무드 선릉점', 'code' => 'GM351']);

        // 김민수: 강남점(지금 센터), 짐무드 선릉점 순서로 더했다
        $this->trainer = Trainer::factory()->create(['name' => '김민수']);
        $this->gangnamCenterTrainer = $this->addCenterTrainer($this->trainer, $this->gangnam, CenterTrainerStatus::ACTIVE, 3);
        $this->seolleungCenterTrainer = $this->addCenterTrainer($this->trainer, $this->seolleung, CenterTrainerStatus::ACTIVE, 2);
        $this->trainer->update(['center_id' => $this->gangnam->id]);

        $this->actingAs($this->trainer);
    }

    private function addCenterTrainer(Trainer $trainer, Center $center, string $status, int $addedDaysAgo): CenterTrainer
    {
        return CenterTrainer::factory()->create([
            'center_id' => $center->id,
            'trainer_id' => $trainer->id,
            'status' => $status,
            'joined_on' => today()->subDays($addedDaysAgo)->toDateString(),
            'created_at' => now()->subDays($addedDaysAgo),
        ]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 지점_제공에_동의해야_소속을_등록하고_동의를_기록한다()
    {
        $this->actingAs($this->trainer)->addCenter(['code' => 'YS728', 'agrees' => []])
            ->assertStatus(403)->assertJsonPath('message', '헬스장에 개인정보를 제공하는 데 동의해주세요.');
        $this->assertSame(0, $this->trainer->consentRecords()->where('document', 'CENTER_THIRD_PARTY')->count());

        $this->addCenter(['code' => 'YS728'])->assertStatus(200);
        $this->assertSame($this->yeoksam->id, $this->trainer->consentRecords()->where('document', 'CENTER_THIRD_PARTY')->sole()->center_id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 초대_기간_7일이_지나면_코드로_더할_수_없고_새_코드를_발급해야_더할_수_있다()
    {
        $this->travel(Center::TRAINER_INVITE_DAYS)->days();
        $this->travel(1)->minutes();

        $this->addCenter(['code' => 'YS728'])->assertStatus(403)->assertJsonPath('message', Center::TRAINER_INVITE_EXPIRED_MESSAGE);

        $owner = Owner::query()->findOrFail($this->yeoksam->owner_id);
        $owner->update(['center_id' => $this->yeoksam->id]);

        // 예전 화면의 복사 경로는 기간을 늘리지 않고, 만료된 코드는 복사 성공으로 답하지 않는다
        $this->actingAs($owner, 'owner')->json('post', '/api/owner/center/trainer-invite')->assertStatus(403);
        $this->actingAs($this->trainer, 'trainer')->addCenter(['code' => 'YS728'])->assertStatus(403);

        $first = $this->actingAs($owner, 'owner')->json('post', '/api/owner/center/trainer-invite-code')->assertStatus(200)->json('data.code');
        $second = $this->actingAs($owner, 'owner')->json('post', '/api/owner/center/trainer-invite-code')->assertStatus(200)->json('data.code');

        $this->actingAs($owner, 'owner')->json('post', '/api/owner/center/trainer-invite')->assertStatus(403);

        // 새로 발급하면 이전 초대 코드와 헬스장 코드는 바로 만료된다
        $this->actingAs($this->trainer, 'trainer');
        $this->addCenter(['code' => $first])->assertStatus(403)->assertJsonPath('message', Center::TRAINER_INVITE_EXPIRED_MESSAGE);
        $this->addCenter(['code' => 'YS728'])->assertStatus(403)->assertJsonPath('message', Center::TRAINER_INVITE_EXPIRED_MESSAGE);
        $this->addCenter(['code' => $second])->assertStatus(200);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 코드를_확인한_뒤_저장하기_전에_새_코드가_발급되면_등록되지_않는다()
    {
        // 저장 트랜잭션이 시작될 때 대표가 새 코드를 발급한 것처럼 만든다
        Event::listen(TransactionBeginning::class, function () {
            if ($this->yeoksam->fresh()->trainer_invite_code === null) {
                $this->yeoksam->issueTrainerInviteCode();
            }
        });

        $this->addCenter(['code' => 'YS728'])->assertStatus(403)->assertJsonPath('message', Center::TRAINER_INVITE_EXPIRED_MESSAGE);
        $this->assertSame(0, CenterTrainer::query()->where('center_id', $this->yeoksam->id)->where('trainer_id', $this->trainer->id)->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function test_deleting_a_center_withdraws_the_third_party_consent(): void
    {
        $this->addCenter(['code' => 'YS728'])->assertStatus(200);
        $centerTrainer = CenterTrainer::query()->where('trainer_id', $this->trainer->id)->where('center_id', $this->yeoksam->id)->sole();

        $this->deleteCenterTrainer($centerTrainer)->assertStatus(200);
        $this->assertNotNull($this->trainer->consentRecords()->where('document', 'CENTER_THIRD_PARTY')->sole()->withdrawn_at);

        $this->addCenter(['code' => 'YS728'])->assertStatus(200);
        $this->assertSame(1, $this->trainer->consentRecords()->where('document', 'CENTER_THIRD_PARTY')->whereNull('withdrawn_at')->count());
    }

    private function addCenter(array $data)
    {
        return $this->json('post', '/api/trainer/center-trainers', ['agrees' => ['third_party' => true], ...$data]);
    }

    private function deleteCenterTrainer(CenterTrainer $centerTrainer)
    {
        return $this->json('delete', "/api/trainer/center-trainers/{$centerTrainer->id}");
    }

    private function selectCenter(Center $center)
    {
        return $this->json('patch', "/api/trainer/centers/{$center->id}/select");
    }

    // 이 트레이너가 그 센터에서 맡은 수업
    private function createLesson(Center $center, Trainer $trainer, ?string $state = null): Lesson
    {
        $centerUser = CenterUser::factory()->create(['center_id' => $center->id]);
        $ptTicket = PtTicket::factory()->create(['center_user_id' => $centerUser->id, 'trainer_id' => $trainer->id]);
        $factory = Lesson::factory()->for($ptTicket);

        return ($state ? $factory->{$state}() : $factory)->create();
    }

    // ─────────────────────────────────────────────────────────────
    // 트레이너 근무 센터 목록
    // ─────────────────────────────────────────────────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_근무_센터_목록을_조회할_수_있다()
    {
        // 다른 트레이너의 소속, 지워진 센터의 소속은 나오지 않는다
        $this->addCenterTrainer(Trainer::factory()->create(), $this->yeoksam, CenterTrainerStatus::ACTIVE, 1);
        $deletedCenter = Center::factory()->create();
        $this->addCenterTrainer($this->trainer, $deletedCenter, CenterTrainerStatus::ACTIVE, 1);
        $deletedCenter->delete();

        $response = $this->json('get', '/api/trainer/center-trainers')->assertStatus(200);

        // 최근에 더한 것부터, 페이지 없이 모두
        $this->assertEquals(
            [$this->seolleungCenterTrainer->id, $this->gangnamCenterTrainer->id],
            collect($response->json('data'))->pluck('id')->all()
        );
        $response->assertJsonMissingPath('meta');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_퇴사_처리된_센터를_근무_센터_목록에서_볼_수_없다()
    {
        $resigned = $this->addCenterTrainer($this->trainer, $this->yeoksam, CenterTrainerStatus::RESIGNED, 1);
        $this->seolleungCenterTrainer->update(['status' => CenterTrainerStatus::ON_LEAVE]);

        $ids = collect($this->json('get', '/api/trainer/center-trainers')->assertStatus(200)->json('data'))->pluck('id');

        $this->assertNotContains($resigned->id, $ids);
        $this->assertContains($this->seolleungCenterTrainer->id, $ids);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_근무_센터_이름을_조회할_수_있다()
    {
        $items = $this->json('get', '/api/trainer/center-trainers')->assertStatus(200)->json('data');

        $this->assertEquals(['짐무드 선릉점', '스트롱핏 강남점'], collect($items)->pluck('center.name')->all());

        // 트레이너에게 가입 코드를 내려주지 않는다
        $this->assertArrayNotHasKey('code', $items[0]['center']);
        $this->assertArrayNotHasKey('business_number', $items[0]['center']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_소속_상태와_입사일을_조회할_수_있다()
    {
        $this->seolleungCenterTrainer->update(['status' => CenterTrainerStatus::ON_LEAVE]);

        $items = $this->json('get', '/api/trainer/center-trainers')->assertStatus(200)->json('data');

        $this->assertEquals(CenterTrainerStatus::ON_LEAVE, $items[0]['status']);
        $this->assertEquals(today()->subDays(2)->toDateString(), $items[0]['joined_on']);
        $this->assertEquals(CenterTrainerStatus::ACTIVE, $items[1]['status']);
        $this->assertEquals(today()->subDays(3)->toDateString(), $items[1]['joined_on']);
    }

    // ─────────────────────────────────────────────────────────────
    // 트레이너 근무 센터 추가
    // ─────────────────────────────────────────────────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_헬스장_코드로_근무_센터를_추가할_수_있다()
    {
        $response = $this->addCenter(['code' => 'YS728'])
            ->assertStatus(200)
            ->assertJsonPath('data.center_id', $this->yeoksam->id)
            ->assertJsonPath('data.trainer_id', $this->trainer->id)
            ->assertJsonPath('data.center.name', '스트롱핏 역삼점');

        $rows = CenterTrainer::query()->where('center_id', $this->yeoksam->id)->where('trainer_id', $this->trainer->id)->get();
        $this->assertCount(1, $rows);
        $this->assertEquals(CenterTrainerStatus::ACTIVE, $rows->first()->status);
        $this->assertEquals(today()->toDateString(), $rows->first()->joined_on);
        $this->assertEquals($rows->first()->id, $response->json('data.id'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_소문자로_넣은_코드로도_추가할_수_있다()
    {
        $this->addCenter(['code' => 'ys728'])->assertStatus(200)->assertJsonPath('data.center_id', $this->yeoksam->id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_검색한_센터를_그_센터의_코드로_추가할_수_있다()
    {
        $this->addCenter(['center_id' => $this->yeoksam->id, 'code' => 'YS728'])
            ->assertStatus(200)
            ->assertJsonPath('data.center_id', $this->yeoksam->id);

        $this->assertEquals(
            CenterTrainerStatus::ACTIVE,
            CenterTrainer::query()->where('center_id', $this->yeoksam->id)->where('trainer_id', $this->trainer->id)->value('status')
        );
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_검색한_센터를_다른_센터의_코드로_추가할_수_없다()
    {
        // 다른 센터(새 센터)의 코드를 넣어도 고른 역삼점에도, 그 코드의 센터에도 소속되지 않는다
        Center::factory()->create(['name' => '바디랩 삼성점', 'code' => 'BL905']);

        $this->addCenter(['center_id' => $this->yeoksam->id, 'code' => 'BL905'])
            ->assertStatus(403)
            ->assertJsonPath('message', '선택하신 헬스장의 가입 코드가 아닙니다.');

        $this->assertEquals(2, CenterTrainer::query()->where('trainer_id', $this->trainer->id)->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_코드_없이_고른_센터만으로_추가할_수_없다()
    {
        // 검색으로 고른 센터도 초대 코드를 넣어야 소속된다 (Figma 수정본 헬스장 추가 · 검색 '센터를 선택한 뒤 초대 코드를 입력하세요.')
        $this->addCenter(['center_id' => $this->yeoksam->id])
            ->assertStatus(422)
            ->assertJsonValidationErrors('code');

        $this->assertFalse(CenterTrainer::query()->where('center_id', $this->yeoksam->id)->exists());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_첫_근무_센터를_추가하면_지금_센터가_그_센터가_된다()
    {
        // 가입 직후라 지금 센터가 없는 트레이너
        $newTrainer = Trainer::factory()->create(['center_id' => null]);

        $this->actingAs($newTrainer)->addCenter(['code' => 'KS482'])->assertStatus(200);

        $this->assertEquals($this->gangnam->id, $newTrainer->fresh()->center_id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_지금_센터가_있으면_추가해도_지금_센터가_바뀌지_않는다()
    {
        $this->addCenter(['code' => 'YS728'])->assertStatus(200);

        $this->assertEquals($this->gangnam->id, $this->trainer->fresh()->center_id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_없는_코드로_추가할_수_없다()
    {
        $this->addCenter(['code' => 'ZZZZZ'])
            ->assertStatus(403)
            ->assertJsonPath('message', '헬스장 코드를 다시 확인해주세요.');

        $this->assertEquals(2, CenterTrainer::query()->where('trainer_id', $this->trainer->id)->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_지워진_센터의_코드로_추가할_수_없다()
    {
        $this->yeoksam->delete();

        $this->addCenter(['code' => 'YS728'])
            ->assertStatus(403)
            ->assertJsonPath('message', '헬스장 코드를 다시 확인해주세요.');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_없는_센터를_골라_추가할_수_없다()
    {
        $this->addCenter(['center_id' => 999999, 'code' => 'YS728'])
            ->assertStatus(403)
            ->assertJsonPath('message', '선택하신 헬스장의 가입 코드가 아닙니다.');

        $this->yeoksam->delete();

        $this->addCenter(['center_id' => $this->yeoksam->id, 'code' => 'YS728'])
            ->assertStatus(403)
            ->assertJsonPath('message', '헬스장 코드를 다시 확인해주세요.');

        $this->assertFalse(CenterTrainer::query()->where('center_id', $this->yeoksam->id)->exists());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_이미_근무_중인_센터를_다시_추가할_수_없다()
    {
        $this->seolleungCenterTrainer->update(['status' => CenterTrainerStatus::ON_LEAVE]);

        foreach ([['code' => 'KS482'], ['center_id' => $this->seolleung->id, 'code' => 'GM351']] as $data) {
            $this->addCenter($data)
                ->assertStatus(403)
                ->assertJsonPath('message', '이미 근무 중인 헬스장입니다.');
        }

        // 휴직 상태는 트레이너가 바꾸지 못한다
        $this->assertEquals(CenterTrainerStatus::ON_LEAVE, $this->seolleungCenterTrainer->fresh()->status);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_퇴사_처리된_센터를_다시_추가할_수_없다()
    {
        $resigned = $this->addCenterTrainer($this->trainer, $this->yeoksam, CenterTrainerStatus::RESIGNED, 1);

        $this->addCenter(['code' => 'YS728'])
            ->assertStatus(403)
            ->assertJsonPath('message', '퇴사 처리된 헬스장입니다. 대표님께 문의해주세요.');

        $this->assertEquals(CenterTrainerStatus::RESIGNED, $resigned->fresh()->status);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_코드에_숫자를_보내면_추가할_수_없다()
    {
        // MySQL 은 숫자로 시작하지 않는 code 를 0 과 같다고 봐서 아무 센터에나 소속될 수 있다. SQLite 에서는 재현되지 않아 규칙만 확인한다
        $this->addCenter(['code' => 0])->assertStatus(422)->assertJsonValidationErrors('code');
        $this->addCenter(['code' => 12345])->assertStatus(422)->assertJsonValidationErrors('code');

        $this->assertEquals(2, CenterTrainer::query()->where('trainer_id', $this->trainer->id)->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_코드를_비우면_추가할_수_없다()
    {
        $this->addCenter([])->assertStatus(422)->assertJsonValidationErrors('code')->assertJsonMissingValidationErrors('center_id');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너가_같은_센터를_동시에_두_번_추가해도_소속은_하나다()
    {
        /*
         * 동시 요청은 테스트 DB(SQLite)에서 재현되지 않는다. MySQL 에서 같은 토큰으로 두 요청을 동시에 보내 행이 하나인지 확인한다.
         * 여기서는 요청이 이어서 들어온 경우와, 확인을 지나쳐도 unique (center_id, trainer_id) 가 두 번째 행을 막는지만 본다
         */
        $this->addCenter(['code' => 'YS728'])->assertStatus(200);
        $this->addCenter(['code' => 'YS728'])->assertStatus(403)->assertJsonPath('message', '이미 근무 중인 헬스장입니다.');

        $this->expectException(UniqueConstraintViolationException::class);

        CenterTrainer::query()->create([
            'center_id' => $this->yeoksam->id,
            'trainer_id' => $this->trainer->id,
            'status' => CenterTrainerStatus::ACTIVE,
            'joined_on' => today()->toDateString(),
        ]);
    }

    // ─────────────────────────────────────────────────────────────
    // 트레이너 근무 센터 삭제
    // ─────────────────────────────────────────────────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_근무_센터를_삭제할_수_있다()
    {
        // 그 센터의 PT 상품, 이용권, 회원 연결은 그대로 둔다
        $ptProduct = PtProduct::factory()->create(['center_id' => $this->seolleung->id, 'trainer_id' => $this->trainer->id]);
        $completedLesson = $this->createLesson($this->seolleung, $this->trainer, 'completed');
        $trainerUser = TrainerUser::factory()->create(['trainer_id' => $this->trainer->id, 'center_user_id' => $completedLesson->center_user_id]);

        $this->deleteCenterTrainer($this->seolleungCenterTrainer)->assertStatus(200);

        // soft delete 가 아니라 행을 지운다
        $this->assertDatabaseMissing('center_trainers', ['id' => $this->seolleungCenterTrainer->id]);
        $this->assertDatabaseHas('pt_products', ['id' => $ptProduct->id, 'deleted_at' => null]);
        $this->assertDatabaseHas('pt_tickets', ['id' => $completedLesson->pt_ticket_id, 'deleted_at' => null]);
        $this->assertDatabaseHas('trainer_users', ['id' => $trainerUser->id]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너가_지금_센터를_삭제하면_가장_최근에_추가한_근무_센터가_지금_센터가_된다()
    {
        // 강남점(지금 센터), 짐무드 선릉점, 역삼점(가장 최근) 순서로 더했고, 그 뒤에 퇴사 처리된 소속이 하나 더 있다
        $this->addCenterTrainer($this->trainer, $this->yeoksam, CenterTrainerStatus::ACTIVE, 1);
        $this->addCenterTrainer($this->trainer, Center::factory()->create(), CenterTrainerStatus::RESIGNED, 0);

        $this->deleteCenterTrainer($this->gangnamCenterTrainer)->assertStatus(200);

        $this->assertEquals($this->yeoksam->id, $this->trainer->fresh()->center_id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너가_마지막_근무_센터를_삭제하면_지금_센터가_비워진다()
    {
        $this->deleteCenterTrainer($this->seolleungCenterTrainer)->assertStatus(200);
        $this->deleteCenterTrainer($this->gangnamCenterTrainer)->assertStatus(200);

        $this->assertNull($this->trainer->fresh()->center_id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너가_지금_센터가_아닌_센터를_삭제하면_지금_센터는_그대로다()
    {
        $this->deleteCenterTrainer($this->seolleungCenterTrainer)->assertStatus(200);

        $this->assertEquals($this->gangnam->id, $this->trainer->fresh()->center_id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_다른_트레이너의_소속을_삭제할_수_없다()
    {
        $otherCenterTrainer = $this->addCenterTrainer(Trainer::factory()->create(), $this->gangnam, CenterTrainerStatus::ACTIVE, 1);

        $this->deleteCenterTrainer($otherCenterTrainer)
            ->assertStatus(403)
            ->assertJsonPath('message', '내 근무 센터만 삭제할 수 있습니다.');

        $this->assertDatabaseHas('center_trainers', ['id' => $otherCenterTrainer->id]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_퇴사_처리된_소속을_삭제할_수_없다()
    {
        $resigned = $this->addCenterTrainer($this->trainer, $this->yeoksam, CenterTrainerStatus::RESIGNED, 1);

        $this->deleteCenterTrainer($resigned)
            ->assertStatus(403)
            ->assertJsonPath('message', '내 근무 센터만 삭제할 수 있습니다.');

        $this->assertDatabaseHas('center_trainers', ['id' => $resigned->id, 'status' => CenterTrainerStatus::RESIGNED]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_예정된_수업이_있는_센터를_삭제할_수_없다()
    {
        // 다른 센터의 수업, 같은 센터의 다른 트레이너 수업은 막지 않는다
        $this->createLesson($this->seolleung, $this->trainer);
        $this->createLesson($this->gangnam, Trainer::factory()->create());

        // 예정(SCHEDULED)만 있을 때와 진행 중(IN_PROGRESS)만 있을 때를 따로 본다
        foreach ([null, 'inProgress'] as $state) {
            $lesson = $this->createLesson($this->gangnam, $this->trainer, $state);

            $this->deleteCenterTrainer($this->gangnamCenterTrainer)
                ->assertStatus(403)
                ->assertJsonPath('message', '예정된 수업이 있는 헬스장은 삭제할 수 없습니다.');
            $this->assertDatabaseHas('center_trainers', ['id' => $this->gangnamCenterTrainer->id]);

            $lesson->delete();
        }

        // 완료, 취소 수업만 있으면 지워진다
        $this->createLesson($this->gangnam, $this->trainer, 'completed');
        $this->createLesson($this->gangnam, $this->trainer, 'canceled');

        $this->deleteCenterTrainer($this->gangnamCenterTrainer)->assertStatus(200);
        $this->assertDatabaseMissing('center_trainers', ['id' => $this->gangnamCenterTrainer->id]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_대기_중인_예약_신청이_있는_센터를_삭제할_수_없다()
    {
        // 센터를 지우면 그 센터 신청을 볼 수 없어 회원 신청이 대기로 남는다. 다른 센터 신청, 같은 센터의 다른 트레이너 신청은 막지 않는다
        $bookingOf = fn (Center $center, Trainer $trainer, array $attributes = []) => PtBooking::factory()->create([
            'center_user_id' => CenterUser::factory()->create(['center_id' => $center->id])->id,
            'trainer_id' => $trainer->id,
            ...$attributes,
        ]);
        $bookingOf($this->seolleung, $this->trainer);
        $bookingOf($this->gangnam, Trainer::factory()->create());
        $pending = $bookingOf($this->gangnam, $this->trainer);

        $this->deleteCenterTrainer($this->gangnamCenterTrainer)
            ->assertStatus(403)
            ->assertJsonPath('message', '대기 중인 예약 신청이 있는 헬스장은 삭제할 수 없습니다.');
        $this->assertDatabaseHas('center_trainers', ['id' => $this->gangnamCenterTrainer->id]);

        // 반려하거나 예약 시각이 지난 대기 신청만 남으면 지워진다 (지난 대기 신청은 응답 대기에 나오지 않는다)
        $pending->update(['status' => PtBookingStatus::REJECTED]);
        $bookingOf($this->gangnam, $this->trainer, ['scheduled_started_at' => now()->subHour()->format('Y-m-d H:i:s'), 'scheduled_ended_at' => now()->format('Y-m-d H:i:s')]);

        $this->deleteCenterTrainer($this->gangnamCenterTrainer)->assertStatus(200);
        $this->assertDatabaseMissing('center_trainers', ['id' => $this->gangnamCenterTrainer->id]);
    }

    // ─────────────────────────────────────────────────────────────
    // 트레이너 지금 센터 바꾸기
    // ─────────────────────────────────────────────────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_근무_센터_중에서_지금_센터를_바꿀_수_있다()
    {
        $this->selectCenter($this->seolleung)
            ->assertStatus(200)
            ->assertJsonPath('data.id', $this->trainer->id)
            ->assertJsonPath('data.center_id', $this->seolleung->id)
            ->assertJsonPath('data.center.id', $this->seolleung->id);

        $this->assertEquals($this->seolleung->id, $this->trainer->fresh()->center_id);

        // 휴직 중인 센터도 고를 수 있다
        $this->gangnamCenterTrainer->update(['status' => CenterTrainerStatus::ON_LEAVE]);

        $this->selectCenter($this->gangnam)->assertStatus(200);
        $this->assertEquals($this->gangnam->id, $this->trainer->fresh()->center_id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_근무하지_않는_센터를_지금_센터로_고를_수_없다()
    {
        $this->selectCenter($this->yeoksam)
            ->assertStatus(403)
            ->assertJsonPath('message', '근무 중인 헬스장만 선택할 수 있습니다.');

        $this->assertEquals($this->gangnam->id, $this->trainer->fresh()->center_id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_퇴사_처리된_센터를_지금_센터로_고를_수_없다()
    {
        $this->addCenterTrainer($this->trainer, $this->yeoksam, CenterTrainerStatus::RESIGNED, 1);

        $this->selectCenter($this->yeoksam)
            ->assertStatus(403)
            ->assertJsonPath('message', '근무 중인 헬스장만 선택할 수 있습니다.');

        $this->assertEquals($this->gangnam->id, $this->trainer->fresh()->center_id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_트레이너_근무_센터_API_를_쓸_수_없다()
    {
        // 회원, 대표 토큰은 trainer 가드에서 통하지 않아 401 이다 (TrainerMiddleware)
        $this->actingAs($this->user);

        $this->json('get', '/api/trainer/center-trainers')->assertStatus(401)->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE);
        $this->addCenter(['code' => 'YS728'])->assertStatus(401);

        $this->assertFalse(CenterTrainer::query()->where('center_id', $this->yeoksam->id)->exists());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 로그인하지_않으면_근무_센터_목록을_조회할_수_없다()
    {
        $this->logout();

        $this->json('get', '/api/trainer/center-trainers')->assertStatus(401);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_id가_같은_대표의_센터_가입_코드를_받지_않는다()
    {
        // 대표(owners)와 트레이너(trainers)는 id 가 겹칠 수 있다. 센터의 대표인지는 계정 종류까지 같아야 한다 (CenterResource)
        $this->assertEquals($this->gangnam->owner_id, $this->trainer->id);

        $rows = $this->actingAs($this->trainer)
            ->json('get', '/api/trainer/center-trainers')
            ->assertStatus(200)
            ->json('data');

        $gangnamRow = collect($rows)->firstWhere('center.id', $this->gangnam->id);
        $this->assertArrayNotHasKey('code', $gangnamRow['center']);
        $this->assertArrayNotHasKey('business_number', $gangnamRow['center']);
    }

    // ─────────────────────────────────────────────────────────────
    // 관리자 트레이너 소속
    // ─────────────────────────────────────────────────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_트레이너_소속_목록을_조회할_수_있다()
    {
        $resigned = $this->addCenterTrainer(Trainer::factory()->create(), $this->gangnam, CenterTrainerStatus::RESIGNED, 10);

        $this->actingAs($this->admin, 'admin');

        $response = $this->json('get', '/api/admin/center-trainers')
            ->assertStatus(200)
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('meta.per_page', 10);
        $this->assertEquals('김민수', collect($response->json('data'))->firstWhere('id', $this->gangnamCenterTrainer->id)['trainer']['name']);
        $this->assertEquals('스트롱핏 강남점', collect($response->json('data'))->firstWhere('id', $this->gangnamCenterTrainer->id)['center']['name']);

        $this->json('get', '/api/admin/center-trainers', ['center_id' => $this->gangnam->id])->assertStatus(200)->assertJsonCount(2, 'data');
        $this->json('get', '/api/admin/center-trainers', ['status' => CenterTrainerStatus::RESIGNED])
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $resigned->id);

        $ids = collect($this->json('get', '/api/admin/center-trainers', ['order_by' => 'joined_on', 'order_direction' => 'asc'])->json('data'))->pluck('id');
        $this->assertEquals([$resigned->id, $this->gangnamCenterTrainer->id, $this->seolleungCenterTrainer->id], $ids->all());

        // 정렬은 id, joined_on 만 받는다
        $this->json('get', '/api/admin/center-trainers', ['order_by' => 'no_such_column'])->assertStatus(422)->assertJsonValidationErrors('order_by');
        $this->json('get', '/api/admin/center-trainers', ['status' => 'WORKING'])->assertStatus(422);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_트레이너_소속_상세를_조회할_수_있다()
    {
        // 탈퇴한 트레이너도 이름이 보인다
        $this->trainer->delete();

        $this->actingAs($this->admin, 'admin')
            ->json('get', "/api/admin/center-trainers/{$this->gangnamCenterTrainer->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.id', $this->gangnamCenterTrainer->id)
            ->assertJsonPath('data.center.name', '스트롱핏 강남점')
            ->assertJsonPath('data.center.code', 'KS482')
            ->assertJsonPath('data.trainer.name', '김민수');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_소속_상태와_입사일을_수정할_수_있다()
    {
        $this->actingAs($this->admin, 'admin')
            ->json('patch', "/api/admin/center-trainers/{$this->seolleungCenterTrainer->id}", [
                'status' => CenterTrainerStatus::ON_LEAVE,
                'joined_on' => '2024-11-02',
            ])
            ->assertStatus(200)
            ->assertJsonPath('data.status', CenterTrainerStatus::ON_LEAVE);

        $centerTrainer = $this->seolleungCenterTrainer->fresh();
        $this->assertEquals(CenterTrainerStatus::ON_LEAVE, $centerTrainer->status);
        $this->assertEquals('2024-11-02', $centerTrainer->joined_on);

        $this->json('patch', "/api/admin/center-trainers/{$this->seolleungCenterTrainer->id}", ['status' => 'WORKING', 'joined_on' => '2024-11-02'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('status');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자가_퇴사로_바꾸면_트레이너의_지금_센터를_다시_정한다()
    {
        $this->actingAs($this->admin, 'admin')
            ->json('patch', "/api/admin/center-trainers/{$this->gangnamCenterTrainer->id}", [
                'status' => CenterTrainerStatus::RESIGNED,
                'joined_on' => $this->gangnamCenterTrainer->joined_on,
            ])
            ->assertStatus(200);

        $this->assertEquals($this->seolleung->id, $this->trainer->fresh()->center_id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자도_예정_수업이나_대기_신청이_있는_트레이너를_퇴사로_바꿀_수_없다()
    {
        // 대표 퇴사 처리와 같다. 퇴사한 센터는 트레이너가 지금 센터로 고를 수 없어 그 수업을 시작하거나 신청을 반려할 수 없다 (정해야할것 11-K, 07-12)
        $updateAdmin = fn (string $status) => $this->actingAs($this->admin, 'admin')->json('patch', "/api/admin/center-trainers/{$this->gangnamCenterTrainer->id}", [
            'status' => $status,
            'joined_on' => $this->gangnamCenterTrainer->joined_on,
        ]);

        $lesson = $this->createLesson($this->gangnam, $this->trainer);
        $updateAdmin(CenterTrainerStatus::RESIGNED)->assertStatus(403)->assertJsonPath('message', '예정된 수업이 있어 퇴사로 바꿀 수 없습니다.');
        $lesson->update(['status' => LessonStatus::COMPLETED]);

        $this->createAwaitingBooking($this->gangnam, $this->trainer);
        $updateAdmin(CenterTrainerStatus::RESIGNED)->assertStatus(403)->assertJsonPath('message', '대기 중인 예약 신청이 있어 퇴사로 바꿀 수 없습니다.');

        $this->assertEquals(CenterTrainerStatus::ACTIVE, $this->gangnamCenterTrainer->fresh()->status);
        $this->assertEquals($this->gangnam->id, $this->trainer->fresh()->center_id);

        // 휴직으로는 바꿀 수 있다
        $updateAdmin(CenterTrainerStatus::ON_LEAVE)->assertStatus(200);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_트레이너_소속을_여러_개_삭제할_수_있다()
    {
        $otherTrainer = Trainer::factory()->create();
        $otherCenterTrainer = $this->addCenterTrainer($otherTrainer, $this->yeoksam, CenterTrainerStatus::ACTIVE, 1);
        $otherTrainer->update(['center_id' => $this->yeoksam->id]);

        $this->actingAs($this->admin, 'admin')
            ->json('delete', '/api/admin/center-trainers', ['ids' => [$this->gangnamCenterTrainer->id, $otherCenterTrainer->id]])
            ->assertStatus(200);

        $this->assertDatabaseMissing('center_trainers', ['id' => $this->gangnamCenterTrainer->id]);
        $this->assertDatabaseMissing('center_trainers', ['id' => $otherCenterTrainer->id]);
        $this->assertDatabaseHas('center_trainers', ['id' => $this->seolleungCenterTrainer->id]);

        // 지운 행마다 트레이너 지금 센터를 다시 정한다
        $this->assertEquals($this->seolleung->id, $this->trainer->fresh()->center_id);
        $this->assertNull($otherTrainer->fresh()->center_id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_관리자_소속_API_를_쓸_수_없다()
    {
        $this->json('get', '/api/admin/center-trainers')->assertStatus(401)->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_입사일을_보낼_때만_고친다()
    {
        $before = $this->gangnamCenterTrainer->joined_on;
        $this->updateOwnerTrainer($this->gangnamCenterTrainer, ['status' => CenterTrainerStatus::ACTIVE])->assertStatus(200);
        $this->assertEquals($before, $this->gangnamCenterTrainer->fresh()->joined_on);

        $this->updateOwnerTrainer($this->gangnamCenterTrainer, ['status' => CenterTrainerStatus::ACTIVE, 'joined_on' => '2025-03-04'])->assertStatus(200);
        $this->assertDatabaseHas('center_trainers', ['id' => $this->gangnamCenterTrainer->id, 'joined_on' => '2025-03-04']);

        $this->updateOwnerTrainer($this->gangnamCenterTrainer, ['status' => CenterTrainerStatus::ACTIVE, 'joined_on' => today()->addDay()->toDateString()])
            ->assertStatus(422)->assertJsonPath('message', '입사일은 미래 날짜로 정할 수 없습니다.');
        $this->assertDatabaseHas('center_trainers', ['id' => $this->gangnamCenterTrainer->id, 'joined_on' => '2025-03-04']);
    }

    // ─────────────────────────────────────────────────────────────
    // 11 대표 트레이너 관리
    // ─────────────────────────────────────────────────────────────

    // 강남점(지금 센터)과 역삼점을 가진 대표
    private function getOwner(): Owner
    {
        $owner = $this->gangnam->owner;
        $owner->update(['center_id' => $this->gangnam->id]);

        return $owner;
    }

    private function getOwnerTrainers(array $query = [])
    {
        return $this->actingAs($this->getOwner())->json('get', '/api/owner/center-trainers', $query);
    }

    private function updateOwnerTrainer(CenterTrainer $centerTrainer, array $data)
    {
        return $this->actingAs($this->getOwner())->json('patch', "/api/owner/center-trainers/{$centerTrainer->id}", ['name' => '김민수', ...$data]);
    }

    private function deleteOwnerTrainer(CenterTrainer $centerTrainer)
    {
        return $this->actingAs($this->getOwner())->json('delete', "/api/owner/center-trainers/{$centerTrainer->id}");
    }

    // 강남점 트레이너. 지금 센터는 강남점이다
    private function createGangnamTrainer(string $name, string $status, string $joinedOn): CenterTrainer
    {
        $trainer = Trainer::factory()->create(['name' => $name, 'center_id' => $this->gangnam->id]);

        return CenterTrainer::factory()->create(['center_id' => $this->gangnam->id, 'trainer_id' => $trainer->id, 'status' => $status, 'joined_on' => $joinedOn]);
    }

    // 그 트레이너에게 강남점 회원의 응답을 기다리는 예약 신청 (내일 19:00)
    private function createAwaitingBooking(Center $center, Trainer $trainer): PtBooking
    {
        return PtBooking::factory()->startingAt(today()->addDay()->setTime(19, 0))->create([
            'center_user_id' => CenterUser::factory()->create(['center_id' => $center->id])->id,
            'trainer_id' => $trainer->id,
        ]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_트레이너_숫자_카드와_상태별_인원을_조회할_수_있다()
    {
        $this->travelTo(Carbon::parse('2026-11-19 10:00:00'));

        $this->gangnamCenterTrainer->update(['joined_on' => '2026-11-02']);
        $this->createGangnamTrainer('노수민', CenterTrainerStatus::ON_LEAVE, '2026-10-31');
        $this->createGangnamTrainer('조현우', CenterTrainerStatus::RESIGNED, '2024-11-02');
        // 같은 대표의 다른 지점(역삼점)과 다른 센터 소속은 세지 않는다
        $this->addCenterTrainer(Trainer::factory()->create(), $this->yeoksam, CenterTrainerStatus::ACTIVE, 1);

        $this->actingAs($this->getOwner())
            ->json('get', '/api/owner/center-trainers/summary')
            ->assertStatus(200)
            ->assertJsonPath('data.total_count', 3)
            ->assertJsonPath('data.joined_this_month_count', 1)
            ->assertJsonPath('data.status_counts', [CenterTrainerStatus::ACTIVE => 1, CenterTrainerStatus::ON_LEAVE => 1, CenterTrainerStatus::RESIGNED => 1]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_자기_센터_트레이너_목록을_조회할_수_있다()
    {
        $this->gangnamCenterTrainer->update(['joined_on' => '2024-11-02']);
        $parkJungho = $this->createGangnamTrainer('박정호', CenterTrainerStatus::ACTIVE, '2025-03-01');
        $leeJiwon = $this->createGangnamTrainer('이지원', CenterTrainerStatus::ACTIVE, '2025-03-01');
        $this->addCenterTrainer(Trainer::factory()->create(), $this->yeoksam, CenterTrainerStatus::ACTIVE, 1);

        // 입사일 최근순, 같으면 id 역순. 트레이너 이름과 연락처, 표 계산값을 같이 준다
        $response = $this->getOwnerTrainers(['per_page' => 2])->assertStatus(200);

        $this->assertEquals([$leeJiwon->id, $parkJungho->id], collect($response->json('data'))->pluck('id')->all());
        $response->assertJsonPath('meta.total', 3)
            ->assertJsonPath('data.0.trainer.name', '이지원')
            ->assertJsonPath('data.0.user_count', 0)
            ->assertJsonPath('data.0.single_pt_amount', 0);

        $this->getOwnerTrainers(['page' => 2, 'per_page' => 2])->assertStatus(200)->assertJsonPath('data.0.id', $this->gangnamCenterTrainer->id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_상태로_트레이너_목록을_거를_수_있다()
    {
        $onLeave = $this->createGangnamTrainer('노수민', CenterTrainerStatus::ON_LEAVE, '2025-01-01');
        $resigned = $this->createGangnamTrainer('조현우', CenterTrainerStatus::RESIGNED, '2025-01-01');

        $idsOf = fn (string $status) => collect($this->getOwnerTrainers(['status' => $status])->assertStatus(200)->json('data'))->pluck('id')->all();

        // 회원 모달의 담당 트레이너 목록은 status ACTIVE 로 부른다
        $this->assertEquals([$this->gangnamCenterTrainer->id], $idsOf(CenterTrainerStatus::ACTIVE));
        $this->assertEquals([$onLeave->id], $idsOf(CenterTrainerStatus::ON_LEAVE));
        $this->assertEquals([$resigned->id], $idsOf(CenterTrainerStatus::RESIGNED));

        $this->getOwnerTrainers(['status' => 'WORKING'])->assertStatus(422);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_이름으로_트레이너를_검색할_수_있다()
    {
        $this->createGangnamTrainer('박정호', CenterTrainerStatus::ACTIVE, '2025-01-01');

        $rows = $this->getOwnerTrainers(['word' => '민수'])->assertStatus(200)->json('data');

        $this->assertEquals([$this->gangnamCenterTrainer->id], collect($rows)->pluck('id')->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_트레이너_정보와_상태를_수정할_수_있다()
    {
        $contact = $this->trainer->contact;

        $this->updateOwnerTrainer($this->gangnamCenterTrainer, [
            'name' => '김민수 코치',
            'status' => CenterTrainerStatus::ON_LEAVE,
            'contact' => '01099998888',
            'email' => 'minsu@gmail.com',
        ])
            ->assertStatus(200)
            ->assertJsonPath('data.status', CenterTrainerStatus::ON_LEAVE)
            ->assertJsonPath('data.trainer.name', '김민수 코치');

        // 이름은 트레이너 계정 이름을, 상태는 이 센터 소속을 바꾼다. 연락처는 로그인 번호라 바꾸지 않고 이메일 칸은 없다 (정해야할것 11-J, 11-R)
        $this->assertEquals(['김민수 코치', $contact], [$this->trainer->fresh()->name, $this->trainer->fresh()->contact]);
        $this->assertEquals(CenterTrainerStatus::ON_LEAVE, $this->gangnamCenterTrainer->fresh()->status);
        $this->assertEquals(CenterTrainerStatus::ACTIVE, $this->seolleungCenterTrainer->fresh()->status);

        $this->updateOwnerTrainer($this->gangnamCenterTrainer, ['status' => 'WORKING'])->assertStatus(422);
        $this->updateOwnerTrainer($this->gangnamCenterTrainer, ['name' => '', 'status' => CenterTrainerStatus::ACTIVE])->assertStatus(422);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_예정_수업이_있는_트레이너를_퇴사로_바꿀_수_없다()
    {
        foreach ([null, 'inProgress'] as $state) {
            $lesson = $this->createLesson($this->gangnam, $this->trainer, $state);

            $this->updateOwnerTrainer($this->gangnamCenterTrainer, ['status' => CenterTrainerStatus::RESIGNED])
                ->assertStatus(403)
                ->assertJsonPath('message', '예정된 수업이 있어 퇴사로 바꿀 수 없습니다.');

            $this->assertEquals(CenterTrainerStatus::ACTIVE, $this->gangnamCenterTrainer->fresh()->status);
            $this->assertEquals($this->gangnam->id, $this->trainer->fresh()->center_id);

            // 휴직으로는 바꿀 수 있다
            $this->updateOwnerTrainer($this->gangnamCenterTrainer, ['status' => CenterTrainerStatus::ON_LEAVE])->assertStatus(200);
            CenterTrainer::query()->whereKey($this->gangnamCenterTrainer->id)->update(['status' => CenterTrainerStatus::ACTIVE]);
            $lesson->update(['status' => LessonStatus::COMPLETED]);
        }

        // 다른 센터의 예정 수업은 막지 않는다
        $this->createLesson($this->seolleung, $this->trainer);
        $this->updateOwnerTrainer($this->gangnamCenterTrainer, ['status' => CenterTrainerStatus::RESIGNED])->assertStatus(200);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_퇴사_처리가_잠금을_기다리는_사이_수락된_수업이_생기면_퇴사로_바꾸지_않는다()
    {
        // 트레이너 예약 수락(트레이너 행을 잡고 수업을 만든다)이 먼저 끝난 순서를 흉내 낸다. 트레이너 행을 잡은 뒤 수업을 본다
        $this->changeWhenLocked($this->trainer, fn () => $this->createLesson($this->gangnam, $this->trainer));

        $this->updateOwnerTrainer($this->gangnamCenterTrainer, ['status' => CenterTrainerStatus::RESIGNED])
            ->assertStatus(403)
            ->assertJsonPath('message', '예정된 수업이 있어 퇴사로 바꿀 수 없습니다.');

        $this->assertEquals(CenterTrainerStatus::ACTIVE, $this->gangnamCenterTrainer->fresh()->status);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_트레이너_정보를_수정할_때_트레이너_계정_행을_먼저_잡는다()
    {
        // 예약 신청, 수락, 근무 센터 추가, 삭제와 같이 트레이너 계정 행을 먼저 잡는다 (00 공통 규칙 잠그는 순서). 교착은 SQLite 테스트 DB 로 재현되지 않아 잡는 순서만 본다
        $lockOrder = $this->recordLockOrder([$this->trainer, $this->gangnamCenterTrainer]);

        $this->updateOwnerTrainer($this->gangnamCenterTrainer, ['status' => CenterTrainerStatus::RESIGNED])->assertStatus(200);
        $this->assertEquals(['Trainer', 'CenterTrainer'], $lockOrder->all());

        $lockOrder = $this->recordLockOrder([$this->trainer, $this->gangnamCenterTrainer]);
        $this->deleteOwnerTrainer($this->gangnamCenterTrainer)->assertStatus(200);
        $this->assertEquals(['Trainer', 'CenterTrainer'], $lockOrder->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_대기_중인_예약_신청이_있는_트레이너를_퇴사로_바꿀_수_없다()
    {
        // 퇴사한 센터는 트레이너가 지금 센터로 고를 수 없어 그 신청을 반려할 수 없다 (정해야할것 07-12. 07-11 근무 센터 삭제와 같은 기준)
        $ptBooking = $this->createAwaitingBooking($this->gangnam, $this->trainer);

        $this->updateOwnerTrainer($this->gangnamCenterTrainer, ['status' => CenterTrainerStatus::RESIGNED])
            ->assertStatus(403)
            ->assertJsonPath('message', '대기 중인 예약 신청이 있어 퇴사로 바꿀 수 없습니다.');

        // 휴직 트레이너는 신청을 수락, 반려할 수 있어 막지 않는다 (정해야할것 07-14)
        $this->updateOwnerTrainer($this->gangnamCenterTrainer, ['status' => CenterTrainerStatus::ON_LEAVE])->assertStatus(200);

        // 예약 시각이 지난 대기 신청은 응답 대기에 나오지 않아 막지 않는다
        $ptBooking->update(['scheduled_started_at' => today()->subDay()->setTime(19, 0)->format('Y-m-d H:i:s'), 'scheduled_ended_at' => today()->subDay()->setTime(20, 0)->format('Y-m-d H:i:s')]);
        $this->updateOwnerTrainer($this->gangnamCenterTrainer, ['status' => CenterTrainerStatus::RESIGNED])->assertStatus(200);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_트레이너를_퇴사로_바꾸면_트레이너의_지금_센터를_옮긴다()
    {
        // 지금 센터가 강남점인 김민수를 강남점에서 퇴사로 바꾸면 남은 ACTIVE 소속(짐무드 선릉점)이 지금 센터가 된다
        $this->updateOwnerTrainer($this->gangnamCenterTrainer, ['status' => CenterTrainerStatus::RESIGNED])->assertStatus(200);

        $this->assertEquals($this->seolleung->id, $this->trainer->fresh()->center_id);
        $this->assertEquals(CenterTrainerStatus::RESIGNED, $this->gangnamCenterTrainer->fresh()->status);

        // 남은 ACTIVE 소속이 없으면 비운다
        $parkJungho = $this->createGangnamTrainer('박정호', CenterTrainerStatus::ACTIVE, '2025-01-01');
        $this->updateOwnerTrainer($parkJungho, ['name' => '박정호', 'status' => CenterTrainerStatus::RESIGNED])->assertStatus(200);

        $this->assertNull($parkJungho->trainer->fresh()->center_id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_다른_센터_트레이너를_수정할_수_없다()
    {
        // 다른 대표의 센터 소속, 같은 대표의 다른 지점(지금 센터가 아닌 역삼점) 소속
        $yeoksamCenterTrainer = $this->addCenterTrainer(Trainer::factory()->create(['name' => '도현']), $this->yeoksam, CenterTrainerStatus::ACTIVE, 1);

        foreach ([$this->seolleungCenterTrainer, $yeoksamCenterTrainer] as $centerTrainer) {
            $this->updateOwnerTrainer($centerTrainer, ['name' => '바꾼 이름', 'status' => CenterTrainerStatus::RESIGNED])
                ->assertStatus(403)
                ->assertJsonPath('message', '자기 센터 트레이너만 관리할 수 있습니다.');

            $this->assertEquals(CenterTrainerStatus::ACTIVE, $centerTrainer->fresh()->status);
            $this->assertNotEquals('바꾼 이름', $centerTrainer->trainer->fresh()->name);
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_트레이너를_센터에서_삭제할_수_있다()
    {
        // 끝난 이용권의 완료 수업과 결제
        $completedLesson = $this->createLesson($this->gangnam, $this->trainer, 'completed');
        $completedLesson->ptTicket->update(['started_on' => today()->subMonths(6)->toDateString(), 'expired_on' => today()->subDay()->toDateString()]);
        $payment = Payment::factory()->create(['center_user_id' => $completedLesson->center_user_id, 'trainer_id' => $this->trainer->id, 'pt_ticket_id' => $completedLesson->pt_ticket_id]);

        $this->deleteOwnerTrainer($this->gangnamCenterTrainer)->assertStatus(200);

        // 소속 행을 지운다 (00 대로 행 삭제). 트레이너 계정, 지난 수업, 결제는 그대로다
        $this->assertDatabaseMissing('center_trainers', ['id' => $this->gangnamCenterTrainer->id]);
        $this->assertNotNull($this->trainer->fresh());
        $this->assertNotNull($completedLesson->fresh());
        $this->assertEquals($this->trainer->id, $payment->fresh()->trainer_id);

        // 지금 센터가 이 센터였으면 다시 정한다
        $this->assertEquals($this->seolleung->id, $this->trainer->fresh()->center_id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_명부에서_지운_회원의_이용권이_남은_트레이너를_삭제할_수_있다()
    {
        /*
         * 대표가 명부에서 지운 회원은 회원 표에 없어 담당 트레이너를 바꿀 수 없다 (경로 바인딩 404). 그 회원의 남은 이용권으로 막으면 결제 없는 이용권은 만료까지 트레이너를 지울 수 없다.
         * 이용권의 명부 관계가 withTrashed 라 명부 행 deleted_at 으로 뺀다
         */
        $owner = $this->getOwner();
        $centerUser = CenterUser::factory()->create(['center_id' => $this->gangnam->id]);
        PtTicket::factory()->for($centerUser)->create(['trainer_id' => $this->trainer->id]);
        $this->actingAs($owner)->json('delete', "/api/owner/center-users/{$centerUser->id}")->assertStatus(200);

        $this->deleteOwnerTrainer($this->gangnamCenterTrainer)->assertStatus(200);

        $this->assertDatabaseMissing('center_trainers', ['id' => $this->gangnamCenterTrainer->id]);
        $this->assertEquals($this->seolleung->id, $this->trainer->fresh()->center_id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_담당_PT가_남은_트레이너를_삭제할_수_없다()
    {
        $centerUser = CenterUser::factory()->create(['center_id' => $this->gangnam->id]);

        // 살아 있는 이용권, 시작 전 이용권, 예정 수업, 진행 중 수업
        $blockers = [
            fn () => PtTicket::factory()->for($centerUser)->create(['trainer_id' => $this->trainer->id]),
            fn () => PtTicket::factory()->for($centerUser)->notStarted()->create(['trainer_id' => $this->trainer->id]),
            fn () => $this->createLesson($this->gangnam, $this->trainer)->ptTicket->update(['expired_on' => today()->subDay()->toDateString()]),
            fn () => $this->createLesson($this->gangnam, $this->trainer, 'inProgress')->ptTicket->update(['refunded_at' => now()->format('Y-m-d H:i:s')]),
        ];

        foreach ($blockers as $createBlocker) {
            $createBlocker();

            $this->deleteOwnerTrainer($this->gangnamCenterTrainer)
                ->assertStatus(403)
                ->assertJsonPath('message', '담당 회원의 PT 가 남아 있어 삭제할 수 없습니다.');

            PtTicket::query()->where('trainer_id', $this->trainer->id)->update(['expired_on' => today()->subDay()->toDateString()]);
            Lesson::query()->where('trainer_id', $this->trainer->id)->update(['status' => LessonStatus::COMPLETED]);
        }

        $this->assertDatabaseHas('center_trainers', ['id' => $this->gangnamCenterTrainer->id]);

        // 끝난 이용권, 완료 수업만 남으면 지울 수 있다. 다른 센터 이용권은 막지 않는다
        PtTicket::factory()->for(CenterUser::factory()->create(['center_id' => $this->seolleung->id]))->create(['trainer_id' => $this->trainer->id]);
        $this->deleteOwnerTrainer($this->gangnamCenterTrainer)->assertStatus(200);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_대기_중인_예약_신청이_있는_트레이너를_삭제할_수_없다()
    {
        // 소속이 빠지면 트레이너가 그 센터 신청을 볼 수도, 반려할 수도 없다 (정해야할것 07-12)
        $this->createAwaitingBooking($this->gangnam, $this->trainer);

        $this->deleteOwnerTrainer($this->gangnamCenterTrainer)
            ->assertStatus(403)
            ->assertJsonPath('message', '대기 중인 예약 신청이 있어 삭제할 수 없습니다.');

        $this->assertDatabaseHas('center_trainers', ['id' => $this->gangnamCenterTrainer->id]);

        // 다른 센터의 대기 신청은 막지 않는다
        PtBooking::query()->update(['center_id' => $this->seolleung->id]);
        $this->deleteOwnerTrainer($this->gangnamCenterTrainer)->assertStatus(200);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_다른_센터_트레이너를_삭제할_수_없다()
    {
        $this->deleteOwnerTrainer($this->seolleungCenterTrainer)
            ->assertStatus(403)
            ->assertJsonPath('message', '자기 센터 트레이너만 관리할 수 있습니다.');

        $this->assertDatabaseHas('center_trainers', ['id' => $this->seolleungCenterTrainer->id]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_대표_트레이너_관리를_볼_수_없다()
    {
        $this->json('get', '/api/owner/center-trainers')->assertStatus(401)->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE);
        $this->json('delete', "/api/owner/center-trainers/{$this->gangnamCenterTrainer->id}")->assertStatus(401);

        $this->assertDatabaseHas('center_trainers', ['id' => $this->gangnamCenterTrainer->id]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_트레이너_이름과_연락처를_조회할_수_있다()
    {
        // 대표 경로라 트레이너 연락처가 있다. 관리자가 탈퇴 처리한 트레이너 행도 trainer 가 있고 deleted_at 이 있다
        $withdrawn = $this->createGangnamTrainer('박민수', CenterTrainerStatus::ACTIVE, '2025-01-01');
        $withdrawn->trainer->delete();

        $rows = collect($this->getOwnerTrainers()->assertStatus(200)->json('data'))->keyBy('id');

        $this->assertEquals(['김민수', $this->trainer->contact, null], [$rows[$this->gangnamCenterTrainer->id]['trainer']['name'], $rows[$this->gangnamCenterTrainer->id]['trainer']['contact'], $rows[$this->gangnamCenterTrainer->id]['trainer']['deleted_at']]);
        $this->assertEquals('박민수', $rows[$withdrawn->id]['trainer']['name']);
        $this->assertNotNull($rows[$withdrawn->id]['trainer']['deleted_at']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_입사일과_근속_연차를_조회할_수_있다()
    {
        $this->travelTo(Carbon::parse('2026-11-19 10:00:00'));

        $this->gangnamCenterTrainer->update(['joined_on' => '2024-11-02']);
        $notYetTwoYears = $this->createGangnamTrainer('박정호', CenterTrainerStatus::ACTIVE, '2024-11-20');
        $joinedToday = $this->createGangnamTrainer('김지원', CenterTrainerStatus::ACTIVE, '2026-11-19');

        $rows = collect($this->getOwnerTrainers()->assertStatus(200)->json('data'))->keyBy('id');

        $this->assertEquals(['2024-11-02', 3], [$rows[$this->gangnamCenterTrainer->id]['joined_on'], $rows[$this->gangnamCenterTrainer->id]['tenure_years']]);
        $this->assertEquals(2, $rows[$notYetTwoYears->id]['tenure_years']);
        $this->assertEquals(1, $rows[$joinedToday->id]['tenure_years']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_담당_회원_수와_이번_달_증감을_조회할_수_있다()
    {
        $this->travelTo(Carbon::parse('2026-11-19 12:00:00'));

        $connect = function (Center $center, string $connectedAt) {
            $centerUser = CenterUser::factory()->create(['center_id' => $center->id]);
            TrainerUser::factory()->create(['trainer_id' => $this->trainer->id, 'center_user_id' => $centerUser->id, 'created_at' => $connectedAt, 'updated_at' => $connectedAt]);

            return $centerUser;
        };

        // 지난달 이어진 3명, 이번 달 이어진 2명, 이번 달 명부를 지운 1명(지난달 이어진 사람)
        $leftThisMonth = $connect($this->gangnam, '2026-10-10 10:00:00');
        $connect($this->gangnam, '2026-10-12 10:00:00');
        $connect($this->gangnam, '2026-10-31 23:00:00');
        $connect($this->gangnam, '2026-11-01 00:00:00');
        $connect($this->gangnam, '2026-11-18 10:00:00');
        $leftThisMonth->delete();

        // 지난달에 지운 명부 행은 이번 달 증감에 들지 않는다. 다른 센터에서 이어진 회원은 세지 않는다
        $connect($this->gangnam, '2026-09-01 10:00:00')->forceFill(['deleted_at' => '2026-10-20 10:00:00'])->save();
        $connect($this->seolleung, '2026-11-05 10:00:00');

        $row = collect($this->getOwnerTrainers()->assertStatus(200)->json('data'))->firstWhere('id', $this->gangnamCenterTrainer->id);

        $this->assertEquals([4, 1], [$row['user_count'], $row['user_change_count']]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_이번_달_1회_PT_매출과_건수를_조회할_수_있다()
    {
        $this->travelTo(Carbon::parse('2026-11-19 12:00:00'));

        $pay = function (Center $center, Trainer $trainer, int $lessonCount, int $amount, string $paidAt, array $attributes = []) {
            $centerUser = CenterUser::factory()->create(['center_id' => $center->id]);
            $ptTicket = PtTicket::factory()->for($centerUser)->create(['trainer_id' => $trainer->id, 'lesson_count' => $lessonCount, 'price' => $amount]);

            return Payment::factory()->create(['center_user_id' => $centerUser->id, 'trainer_id' => $trainer->id, 'pt_ticket_id' => $ptTicket->id, 'amount' => $amount, 'paid_at' => $paidAt, ...$attributes]);
        };

        // 이번 달 1회 이용권 결제 2건(90,000, 환불 1건 포함), 15회 이용권 결제 1건, 지난달 1회 결제 1건
        $pay($this->gangnam, $this->trainer, 1, 90000, '2026-11-01 00:00:00');
        $pay($this->gangnam, $this->trainer, 1, 90000, '2026-11-19 11:00:00')->update(['status' => PaymentStatus::REFUNDED, 'refunded_at' => '2026-11-19 11:30:00', 'refund_amount' => 90000]);
        $pay($this->gangnam, $this->trainer, 15, 800000, '2026-11-10 10:00:00');
        $pay($this->gangnam, $this->trainer, 1, 90000, '2026-10-31 23:59:00');

        // 다른 트레이너, 다른 센터 결제는 들어가지 않는다. 지운 1회 이용권의 결제도 1회 PT 결제다
        $pay($this->gangnam, Trainer::factory()->create(), 1, 60000, '2026-11-05 10:00:00');
        $pay($this->seolleung, $this->trainer, 1, 70000, '2026-11-05 10:00:00');
        $pay($this->gangnam, $this->trainer, 1, 50000, '2026-11-06 10:00:00')->ptTicket->delete();

        $row = collect($this->getOwnerTrainers()->assertStatus(200)->json('data'))->firstWhere('id', $this->gangnamCenterTrainer->id);

        $this->assertEquals([230000, 3], [$row['single_pt_amount'], $row['single_pt_count']]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_퇴사_처리한_소속을_삭제할_수_없다()
    {
        $resigned = $this->addCenterTrainer(Trainer::factory()->create(), $this->gangnam, CenterTrainerStatus::RESIGNED, 10);

        $this->actingAs($this->admin, 'admin')->json('delete', '/api/admin/center-trainers', ['ids' => [$this->seolleungCenterTrainer->id, $resigned->id]])
            ->assertStatus(403);

        $this->assertDatabaseHas('center_trainers', ['id' => $resigned->id]);
        $this->assertDatabaseHas('center_trainers', ['id' => $this->seolleungCenterTrainer->id]);
    }


    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_퇴사한_트레이너의_이름은_바꾸지_못하고_다른_값은_고친다()
    {
        $trainer = Trainer::factory()->create(['name' => '김민수']);
        $resigned = $this->addCenterTrainer($trainer, $this->gangnam, CenterTrainerStatus::RESIGNED, 10);
        $joinedOn = today()->subDays(20)->toDateString();

        // 저장된 상태가 퇴사면 이름은 그대로다
        foreach ([CenterTrainerStatus::RESIGNED, CenterTrainerStatus::ACTIVE] as $status) {
            $this->updateOwnerTrainer($resigned, ['name' => '새 이름', 'status' => $status, 'joined_on' => $joinedOn])
                ->assertStatus(403)
                ->assertJsonPath('message', '퇴사한 트레이너의 이름은 바꿀 수 없습니다.');
        }

        $this->assertEquals('김민수', $trainer->fresh()->name);
        $this->assertEquals(CenterTrainerStatus::RESIGNED, $resigned->fresh()->status);
        $this->assertNotEquals($joinedOn, $resigned->fresh()->joined_on);

        $this->updateOwnerTrainer($resigned, ['status' => CenterTrainerStatus::RESIGNED, 'joined_on' => $joinedOn])->assertStatus(200);
        $this->assertEquals($joinedOn, $resigned->fresh()->joined_on);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 지점_제공_동의를_철회하면_그_지점에서_퇴사하고_대표도_되돌릴_수_없다()
    {
        $this->trainer->recordConsent('CENTER_THIRD_PARTY', $this->gangnam->id);

        $this->post("/api/trainer/centers/{$this->gangnam->id}/withdraw-consent", [], ['Accept' => 'application/json'])->assertStatus(200);

        $this->assertSame(CenterTrainerStatus::RESIGNED, $this->gangnamCenterTrainer->refresh()->status);
        $this->assertSame($this->seolleung->id, $this->trainer->refresh()->center_id);
        $this->assertNotNull($this->trainer->consentRecords()->where('center_id', $this->gangnam->id)->sole()->withdrawn_at);
        $this->assertNotNull($this->gangnamCenterTrainer->consent_withdrawn_at);

        $this->gangnam->owner->update(['center_id' => $this->gangnam->id]);
        $this->actingAs($this->gangnam->owner)->json('patch', "/api/owner/center-trainers/{$this->gangnamCenterTrainer->id}", ['name' => '김민수', 'status' => CenterTrainerStatus::ACTIVE])
            ->assertStatus(403)->assertJsonPath('message', CenterTrainer::CONSENT_WITHDRAWN_MESSAGE);

        // 되돌리는 길: 대표가 목록에서 지우면 트레이너가 코드로 다시 등록한다
        $this->json('delete', "/api/owner/center-trainers/{$this->gangnamCenterTrainer->id}")->assertStatus(200);
        $this->actingAs($this->trainer)->addCenter(['code' => 'KS482'])->assertStatus(200);
        $this->assertNull(CenterTrainer::query()->where('center_id', $this->gangnam->id)->where('trainer_id', $this->trainer->id)->sole()->consent_withdrawn_at);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 소속이_아닌_지점의_동의는_철회할_수_없다()
    {
        $this->post("/api/trainer/centers/{$this->yeoksam->id}/withdraw-consent", [], ['Accept' => 'application/json'])->assertStatus(403);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 지점_동의_기록이_없는_예전_소속도_철회하면_본사가_되돌릴_수_없다()
    {
        $this->assertSame(0, $this->trainer->consentRecords()->count());
        $this->post("/api/trainer/centers/{$this->gangnam->id}/withdraw-consent", [], ['Accept' => 'application/json'])->assertStatus(200);

        $this->actingAs(Admin::factory()->create())->json('patch', "/api/admin/center-trainers/{$this->gangnamCenterTrainer->id}", ['status' => CenterTrainerStatus::ON_LEAVE, 'joined_on' => today()->toDateString()])
            ->assertStatus(403)->assertJsonPath('message', CenterTrainer::CONSENT_WITHDRAWN_MESSAGE);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_퇴사했다가_되돌린_트레이너의_이름은_바꾸지_못한다()
    {
        $trainer = Trainer::factory()->create(['name' => '김민수']);
        $centerTrainer = $this->addCenterTrainer($trainer, $this->gangnam, CenterTrainerStatus::RESIGNED, 10);
        $joinedOn = today()->subDays(10)->toDateString();

        $this->updateOwnerTrainer($centerTrainer, ['status' => CenterTrainerStatus::ACTIVE, 'joined_on' => $joinedOn])->assertStatus(200);
        $this->updateOwnerTrainer($centerTrainer, ['name' => '새 이름', 'status' => CenterTrainerStatus::ACTIVE, 'joined_on' => $joinedOn])
            ->assertStatus(403)
            ->assertJsonPath('message', '퇴사한 적이 있는 트레이너의 이름은 바꿀 수 없습니다.');

        $this->assertEquals('김민수', $trainer->fresh()->name);
    }
}
