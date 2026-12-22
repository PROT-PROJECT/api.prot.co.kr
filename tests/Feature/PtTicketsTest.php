<?php

namespace Tests\Feature;

use App\Enums\CenterTrainerStatus;
use App\Enums\LessonStatus;
use App\Models\Center;
use App\Models\CenterUser;
use App\Models\Lesson;
use App\Models\Payment;
use App\Models\PtTicket;
use App\Models\Trainer;
use App\Utils\Constants;
use Carbon\Carbon;
use Tests\BaseTestCase;
use Tests\Concerns\CreatesTrainers;

/*
 * 11 회원과 트레이너 관리: 관리자 PT 이용권 API (목록, 상세, 기간 수정, 일괄 삭제).
 * 회원 PT 이용권 조회는 04 (MembershipsTest), 예약 수락으로 만들기는 07 (PtBookingsTest), 대표 등록은 11 (CenterUsersTest) 에 있다
 */
class PtTicketsTest extends BaseTestCase
{
    use CreatesTrainers;

    private Center $gangnam;

    private Center $yeoksam;

    private Trainer $kimMinsu;

    private CenterUser $leeJihoon;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-06-10 10:00:00'));

        $this->gangnam = Center::factory()->create(['name' => '스트롱핏 강남점']);
        $this->yeoksam = Center::factory()->create(['name' => '스트롱핏 역삼점']);
        $this->kimMinsu = $this->createTrainer('김민수', [$this->gangnam->id => CenterTrainerStatus::ACTIVE]);
        $this->leeJihoon = $this->createCenterUser($this->gangnam->id, '이지훈');

        $this->actingAs($this->admin, 'admin');
    }

    private function createPtTicket(string $startedOn, string $expiredOn, array $attributes = [], ?CenterUser $centerUser = null): PtTicket
    {
        return PtTicket::factory()->for($centerUser ?? $this->leeJihoon)->create([
            'trainer_id' => $this->kimMinsu->id,
            'started_on' => $startedOn,
            'expired_on' => $expiredOn,
            ...$attributes,
        ]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_PT_이용권_목록을_조회할_수_있다()
    {
        $first = $this->createPtTicket('2026-02-13', '2026-06-13', ['name' => '여름맞이 특가 PT 30회권', 'lesson_count' => 30]);
        Lesson::factory()->for($first)->completed()->count(12)->create();
        $second = $this->createPtTicket('2026-03-01', '2026-08-31');
        $parkJungho = $this->createTrainer('박정호', [$this->yeoksam->id => CenterTrainerStatus::ACTIVE]);
        $other = $this->createPtTicket('2026-04-01', '2026-07-31', ['trainer_id' => $parkJungho->id], $this->createCenterUser($this->yeoksam->id, '유다인'));

        $idsOf = fn (array $query) => collect($this->json('get', '/api/admin/pt-tickets', $query)->assertStatus(200)->json('data'))->pluck('id')->all();

        // 최신순, 받는 회원, 센터, 담당 트레이너, 진행 횟수를 같이 준다
        $response = $this->json('get', '/api/admin/pt-tickets')->assertStatus(200);
        $this->assertEquals([$other->id, $second->id, $first->id], collect($response->json('data'))->pluck('id')->all());
        $response->assertJsonPath('data.2.center_user.name', '이*훈')
            ->assertJsonPath('data.2.center.name', '스트롱핏 강남점')
            ->assertJsonPath('data.2.trainer.name', '김민수')
            ->assertJsonPath('data.2.used_count', 12)
            ->assertJsonPath('data.2.remaining_count', 18);

        $this->assertEquals([$second->id, $first->id], $idsOf(['center_id' => $this->gangnam->id]));
        $this->assertEquals([$other->id], $idsOf(['center_user_id' => $other->center_user_id]));
        $this->assertEquals([$other->id], $idsOf(['trainer_id' => $parkJungho->id]));
        // 만료일 기간
        $this->assertEquals([$other->id, $first->id], $idsOf(['started_at' => '2026-06-01', 'ended_at' => '2026-07-31']));
        $this->assertEquals([$first->id, $other->id, $second->id], $idsOf(['order_by' => 'expired_on', 'order_direction' => 'asc']));

        $this->json('get', '/api/admin/pt-tickets', ['order_by' => 'price'])->assertStatus(422);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_PT_이용권_상세를_조회할_수_있다()
    {
        $ptTicket = $this->createPtTicket('2026-02-13', '2026-06-13', ['name' => '여름맞이 특가 PT 30회권', 'lesson_count' => 30, 'refunded_at' => '2026-06-01 10:00:00']);
        // 탈퇴한 담당 트레이너도 이름이 보인다
        $this->kimMinsu->delete();

        $this->json('get', "/api/admin/pt-tickets/{$ptTicket->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.id', $ptTicket->id)
            ->assertJsonPath('data.name', '여름맞이 특가 PT 30회권')
            ->assertJsonPath('data.refunded_at', '2026-06-01 10:00:00')
            ->assertJsonPath('data.trainer.name', '김민수')
            ->assertJsonPath('data.center_user.name', '이*훈')
            ->assertJsonPath('data.center.name', '스트롱핏 강남점');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_PT_이용권_기간을_수정할_수_있다()
    {
        $ptTicket = $this->createPtTicket('2026-02-13', '2026-06-13', ['lesson_count' => 30, 'price' => 2700000]);

        $this->json('patch', "/api/admin/pt-tickets/{$ptTicket->id}", [
            'started_on' => '2026-02-13',
            'expired_on' => '2026-07-13',
            'lesson_count' => 60,
            'trainer_id' => $this->other->id,
        ])
            ->assertStatus(200)
            ->assertJsonPath('data.expired_on', '2026-07-13');

        // 두 날짜만 바꾼다. 횟수, 가격, 담당 트레이너는 그대로다
        $ptTicket->refresh();
        $this->assertEquals(['2026-02-13', '2026-07-13', 30, 2700000, $this->kimMinsu->id], [$ptTicket->started_on, $ptTicket->expired_on, $ptTicket->lesson_count, $ptTicket->price, $ptTicket->trainer_id]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_끝나는_날이_시작일보다_앞선_PT_이용권으로_수정할_수_없다()
    {
        $ptTicket = $this->createPtTicket('2026-02-13', '2026-06-13');

        $this->json('patch', "/api/admin/pt-tickets/{$ptTicket->id}", ['started_on' => '2026-06-14', 'expired_on' => '2026-06-13'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('expired_on');

        $this->assertEquals('2026-02-13', $ptTicket->fresh()->started_on);
    }

    // 이 이용권의 수업 (기본은 예정 수업)
    private function createTicketLesson(PtTicket $ptTicket, string $scheduledStartedAt, array $attributes = []): Lesson
    {
        return Lesson::factory()->for($ptTicket)->create([
            'scheduled_started_at' => $scheduledStartedAt,
            'scheduled_ended_at' => Carbon::parse($scheduledStartedAt)->addHour()->format('Y-m-d H:i:s'),
            ...$attributes,
        ]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_예정_수업이_기간_밖으로_나가게_PT_이용권_기간을_바꿀_수_없다()
    {
        // 기간이 지나면 회원앱 잔여 PT 에서 이용권이 빠지는데, 이미 잡힌 수업은 트레이너가 그대로 시작하고 정산에도 들어간다
        $ptTicket = $this->createPtTicket('2026-02-13', '2026-06-13');
        $this->createTicketLesson($ptTicket, '2026-06-01 10:00:00');
        $this->createTicketLesson($ptTicket, '2026-02-20 10:00:00', ['status' => LessonStatus::COMPLETED]);

        foreach ([['2026-02-13', '2026-05-31'], ['2026-06-02', '2026-06-13']] as [$startedOn, $expiredOn]) {
            $this->json('patch', "/api/admin/pt-tickets/{$ptTicket->id}", ['started_on' => $startedOn, 'expired_on' => $expiredOn])
                ->assertStatus(403)
                ->assertJsonPath('message', '기간 밖에 예정된 수업이 있어 기간을 바꿀 수 없습니다.');
        }
        $this->assertEquals(['2026-02-13', '2026-06-13'], [$ptTicket->fresh()->started_on, $ptTicket->fresh()->expired_on]);

        // 예정 수업이 기간 안에 남으면 바꿀 수 있다. 끝난 수업은 보지 않는다
        $this->json('patch', "/api/admin/pt-tickets/{$ptTicket->id}", ['started_on' => '2026-03-01', 'expired_on' => '2026-06-01'])->assertStatus(200);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_예정_수업이_있는_PT_이용권을_삭제할_수_없다()
    {
        // 지운 이용권의 예정 수업은 트레이너가 그대로 시작하고 정산에도 들어간다. 그 수업은 환불이나 관리자 수업 취소로 먼저 정리한다
        // 고른 이용권 중 하나라도 걸리면 하나도 지우지 않는다
        $first = $this->createPtTicket('2026-02-13', '2026-06-13');
        $second = $this->createPtTicket('2026-03-01', '2026-08-31');
        $lesson = $this->createTicketLesson($second, '2026-06-01 10:00:00', ['status' => LessonStatus::IN_PROGRESS]);

        $this->json('delete', '/api/admin/pt-tickets', ['ids' => [$first->id, $second->id]])
            ->assertStatus(403)
            ->assertJsonPath('message', '예정된 수업이 있는 이용권은 삭제할 수 없습니다.');
        $this->assertNotSoftDeleted($first);
        $this->assertNotSoftDeleted($second);

        $lesson->update(['status' => LessonStatus::CANCELED]);
        $this->json('delete', '/api/admin/pt-tickets', ['ids' => [$first->id, $second->id]])->assertStatus(200);
        $this->assertSoftDeleted($second);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_PT_이용권을_일괄_삭제할_수_있다()
    {
        $first = $this->createPtTicket('2026-02-13', '2026-06-13');
        $second = $this->createPtTicket('2026-03-01', '2026-08-31');
        $kept = $this->createPtTicket('2026-04-01', '2026-09-30');
        $lesson = Lesson::factory()->for($first)->completed()->create();
        $payment = Payment::factory()->create(['center_user_id' => $this->leeJihoon->id, 'pt_ticket_id' => $first->id, 'trainer_id' => $this->kimMinsu->id]);

        $this->json('delete', '/api/admin/pt-tickets', ['ids' => [$first->id, $second->id]])->assertStatus(200);

        // soft delete. 수업과 결제는 남고 지운 이용권 이름이 보인다 (PtTicket 관계는 withTrashed)
        $this->assertSoftDeleted($first);
        $this->assertSoftDeleted($second);
        $this->assertNotSoftDeleted($kept);
        $this->assertEquals($first->name, $lesson->fresh()->ptTicket->name);
        $this->assertEquals($first->name, $payment->fresh()->ptTicket->name);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_공용_수정으로_PT_이용권을_바꿀_수_없다()
    {
        $ptTicket = $this->createPtTicket('2026-02-13', '2026-06-13');

        $this->json('patch', '/api/admin/update', ['model_url' => "/api/admin/pt-tickets/{$ptTicket->id}", 'trainer_id' => $this->other->id])
            ->assertStatus(403)
            ->assertJsonPath('message', 'PT 이용권은 PT 이용권 기간 수정에서 바꿔 주세요.');

        $this->assertEquals($this->kimMinsu->id, $ptTicket->fresh()->trainer_id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_관리자_PT_이용권_API를_쓸_수_없다()
    {
        $this->actingAs($this->kimMinsu)->json('get', '/api/admin/pt-tickets')->assertStatus(401)->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE);
    }
}
