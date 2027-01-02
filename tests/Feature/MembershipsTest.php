<?php

namespace Tests\Feature;

use App\Models\Center;
use App\Models\CenterUser;
use App\Models\Lesson;
use App\Models\Membership;
use App\Models\Owner;
use App\Models\Payment;
use App\Models\PtTicket;
use App\Models\Trainer;
use App\Models\User;
use App\Utils\Constants;
use Carbon\Carbon;
use Tests\BaseTestCase;

/*
 * 04 회원권과 체크인: 회원앱 회원권 정보 (이용 중인 회원권 카드, 잔여 PT 카드).
 * 11 회원과 트레이너 관리: 관리자 회원권 API (목록, 상세, 기간 수정, 일괄 삭제)
 * 회원권 정보 화면 값(2025.10.01 ~ 2026.09.30, 112일 남음)이 맞는 2026년 6월 10일을 오늘로 둔다
 */
class MembershipsTest extends BaseTestCase
{
    private Center $gangnam;

    private Center $yeoksam;

    private CenterUser $centerUser;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-06-10 10:00:00'));

        $owner = Owner::factory()->create();
        $this->gangnam = Center::factory()->create(['owner_id' => $owner->id, 'name' => '스트롱핏 강남점']);
        $this->yeoksam = Center::factory()->create(['owner_id' => $owner->id, 'name' => '스트롱핏 역삼점']);

        $this->user->update(['name' => '이지훈', 'center_id' => $this->gangnam->id]);
        $this->centerUser = CenterUser::factory()->create(['center_id' => $this->gangnam->id, 'user_id' => $this->user->id]);
    }

    private function createMembership(string $startedOn, string $endedOn, array $attributes = [], ?CenterUser $centerUser = null): Membership
    {
        return Membership::factory()->for($centerUser ?? $this->centerUser)->create([
            'started_on' => $startedOn,
            'ended_on' => $endedOn,
            ...$attributes,
        ]);
    }

    private function createPtTicket(string $startedOn, string $expiredOn, array $attributes = [], ?CenterUser $centerUser = null): PtTicket
    {
        return PtTicket::factory()->for($centerUser ?? $this->centerUser)->create([
            'started_on' => $startedOn,
            'expired_on' => $expiredOn,
            ...$attributes,
        ]);
    }

    private function getCurrentMembership()
    {
        return $this->json('get', '/api/memberships/current');
    }

    private function getCurrentPtTicket()
    {
        return $this->json('get', '/api/pt-tickets/current');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_이용_중인_회원권을_조회할_수_있다()
    {
        $this->createMembership('2024-01-01', '2024-12-31', ['name' => '정기 12개월']);
        $active = $this->createMembership('2025-10-01', '2026-09-30', ['name' => '헬스장 이용권', 'months' => 12]);

        $this->getCurrentMembership()
            ->assertStatus(200)
            ->assertJsonPath('data.id', $active->id)
            ->assertJsonPath('data.center.id', $this->gangnam->id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_이용_중인_회원권이_없으면_가장_최근에_끝난_회원권을_받는다()
    {
        $this->createMembership('2025-01-01', '2025-03-31');
        $latestEnded = $this->createMembership('2025-12-01', '2026-02-28');

        $this->getCurrentMembership()
            ->assertStatus(200)
            ->assertJsonPath('data.id', $latestEnded->id)
            ->assertJsonPath('data.is_active', 0);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_회원권이_없으면_빈_값을_받는다()
    {
        $this->getCurrentMembership()->assertStatus(200)->assertJsonPath('data', null);

        // 시작 전인 회원권만 있다
        $this->createMembership('2026-06-11', '2026-09-10');

        $this->getCurrentMembership()->assertStatus(200)->assertJsonPath('data', null);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_환불한_회원권만_있으면_빈_값을_받는다()
    {
        // 기간 안이지만 환불한 회원권, 끝났고 환불한 회원권만 있다 (정해야할것 04-K)
        $this->createMembership('2025-10-01', '2026-09-30', ['refunded_at' => '2026-06-01 10:00:00']);
        $this->createMembership('2025-01-01', '2025-03-31', ['refunded_at' => '2025-02-01 10:00:00']);

        $this->getCurrentMembership()->assertStatus(200)->assertJsonPath('data', null);

        // 환불하지 않은 회원권이 있으면 환불한 회원권보다 먼저 끝났어도 그것이 온다
        $ended = $this->createMembership('2025-12-01', '2026-02-28');

        $this->getCurrentMembership()->assertStatus(200)->assertJsonPath('data.id', $ended->id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_다른_센터_회원권을_조회하지_않는다()
    {
        // 헬스장을 바꾸기 전 역삼점 명부 행의 기간 안인 회원권
        $yeoksamCenterUser = CenterUser::factory()->create(['center_id' => $this->yeoksam->id, 'user_id' => $this->user->id]);
        $this->createMembership('2026-05-01', '2026-07-31', [], $yeoksamCenterUser);

        $this->getCurrentMembership()->assertStatus(200)->assertJsonPath('data', null);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_센터를_고르지_않았으면_회원권을_조회할_수_없다()
    {
        $this->user->update(['center_id' => null]);

        $this->getCurrentMembership()
            ->assertStatus(403)
            ->assertJsonPath('message', Center::NOT_SELECTED_MESSAGE);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_회원권_이름과_기간을_조회할_수_있다()
    {
        $this->createMembership('2025-10-01', '2026-09-30', ['name' => '헬스장 이용권', 'months' => 12, 'price' => 790000]);

        $this->getCurrentMembership()
            ->assertStatus(200)
            ->assertJsonPath('data.center_user_id', $this->centerUser->id)
            ->assertJsonPath('data.name', '헬스장 이용권')
            ->assertJsonPath('data.months', 12)
            ->assertJsonPath('data.price', 790000)
            ->assertJsonPath('data.started_on', '2025-10-01')
            ->assertJsonPath('data.ended_on', '2026-09-30');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_남은_일수를_조회할_수_있다()
    {
        $this->createMembership('2025-10-01', '2026-09-30');

        $this->getCurrentMembership()->assertStatus(200)->assertJsonPath('data.remaining_days', 112);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_이용중_여부를_조회할_수_있다()
    {
        $ended = $this->createMembership('2025-12-01', '2026-02-28');

        $this->getCurrentMembership()->assertStatus(200)->assertJsonPath('data.id', $ended->id)->assertJsonPath('data.is_active', 0);

        $active = $this->createMembership('2025-10-01', '2026-09-30');

        $this->getCurrentMembership()->assertStatus(200)->assertJsonPath('data.id', $active->id)->assertJsonPath('data.is_active', 1);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_회원권_센터를_조회할_수_있다()
    {
        $this->createMembership('2025-10-01', '2026-09-30');

        $this->getCurrentMembership()->assertStatus(200)->assertJsonPath('data.center.name', '스트롱핏 강남점');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_남은_PT_이용권을_조회할_수_있다()
    {
        $ticket = $this->createPtTicket('2026-02-13', '2026-06-13');

        $this->getCurrentPtTicket()
            ->assertStatus(200)
            ->assertJsonPath('data.id', $ticket->id)
            ->assertJsonPath('data.used_count', 0)
            ->assertJsonPath('data.remaining_count', 10);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_PT_이용권이_여럿이면_남은_횟수가_있고_먼저_끝나는_것을_받는다()
    {
        // 가장 먼저 끝나지만 1회를 모두 썼다
        $exhausted = $this->createPtTicket('2026-05-01', '2026-06-11', ['lesson_count' => 1]);
        Lesson::factory()->for($exhausted)->completed()->create();

        $this->createPtTicket('2026-03-01', '2026-08-31');
        $endsInJune = $this->createPtTicket('2026-03-01', '2026-06-30');

        $this->getCurrentPtTicket()->assertStatus(200)->assertJsonPath('data.id', $endsInJune->id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_남은_PT_이용권이_없으면_빈_값을_받는다()
    {
        $this->getCurrentPtTicket()->assertStatus(200)->assertJsonPath('data', null);

        $this->createPtTicket('2025-12-01', '2026-06-09');
        $exhausted = $this->createPtTicket('2026-05-01', '2026-08-31', ['lesson_count' => 2]);
        Lesson::factory()->for($exhausted)->completed()->count(2)->create();

        $this->getCurrentPtTicket()->assertStatus(200)->assertJsonPath('data', null);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_센터를_고르지_않았으면_PT_이용권을_조회할_수_없다()
    {
        $this->user->update(['center_id' => null]);

        $this->getCurrentPtTicket()
            ->assertStatus(403)
            ->assertJsonPath('message', Center::NOT_SELECTED_MESSAGE);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_PT_이용권_이름과_기간을_조회할_수_있다()
    {
        $this->createPtTicket('2026-02-13', '2026-06-13', ['name' => '여름맞이 특가 PT 30회권', 'lesson_count' => 30]);

        $this->getCurrentPtTicket()
            ->assertStatus(200)
            ->assertJsonPath('data.center_user_id', $this->centerUser->id)
            ->assertJsonPath('data.name', '여름맞이 특가 PT 30회권')
            ->assertJsonPath('data.lesson_count', 30)
            ->assertJsonPath('data.started_on', '2026-02-13')
            ->assertJsonPath('data.expired_on', '2026-06-13');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_남은_횟수를_조회할_수_있다()
    {
        $ticket = $this->createPtTicket('2026-02-13', '2026-06-13', ['lesson_count' => 30]);
        Lesson::factory()->for($ticket)->completed()->count(12)->create();
        Lesson::factory()->for($ticket)->canceled()->create();

        $this->getCurrentPtTicket()
            ->assertStatus(200)
            ->assertJsonPath('data.used_count', 12)
            ->assertJsonPath('data.remaining_count', 18);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_회원권_정보_API를_쓸_수_없다()
    {
        // 트레이너 토큰은 회원 경로의 api 가드, 대표 경로의 owner 가드에서 통하지 않아 401 이다
        $this->actingAs(Trainer::factory()->create(['center_id' => $this->gangnam->id]));

        $this->getCurrentMembership()->assertStatus(401);
        $this->getCurrentPtTicket()->assertStatus(401);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_회원권_목록을_조회할_수_있다()
    {
        $first = $this->createMembership('2026-01-01', '2026-03-31', ['name' => '정기 3개월']);
        $second = $this->createMembership('2026-04-01', '2026-06-30', ['name' => '정기 3개월']);
        $other = $this->createMembership('2026-05-01', '2026-05-31', ['name' => '정기 1개월'], CenterUser::factory()->create(['center_id' => $this->yeoksam->id]));

        $this->actingAs($this->admin, 'admin');
        $idsOf = fn (array $query) => collect($this->json('get', '/api/admin/memberships', $query)->assertStatus(200)->json('data'))->pluck('id')->all();

        // 최신순, 받는 회원과 센터 이름을 같이 준다
        $this->json('get', '/api/admin/memberships')
            ->assertStatus(200)
            ->assertJsonPath('data.0.center.name', '스트롱핏 역삼점')
            ->assertJsonPath('data.1.center_user.name', '이*훈')
            ->assertJsonPath('meta.per_page', 10);
        $this->assertEquals([$other->id, $second->id, $first->id], $idsOf([]));

        $this->assertEquals([$second->id, $first->id], $idsOf(['center_id' => $this->gangnam->id]));
        $this->assertEquals([$other->id], $idsOf(['center_user_id' => $other->center_user_id]));
        // 종료일 기간
        $this->assertEquals([$other->id, $second->id], $idsOf(['started_at' => '2026-05-01', 'ended_at' => '2026-06-30']));
        $this->assertEquals([$first->id, $other->id, $second->id], $idsOf(['order_by' => 'ended_on', 'order_direction' => 'asc']));

        $this->json('get', '/api/admin/memberships', ['order_by' => 'price'])->assertStatus(422);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_회원권_상세를_조회할_수_있다()
    {
        $membership = $this->createMembership('2025-10-01', '2026-09-30', ['name' => '헬스장 이용권', 'months' => 12, 'price' => 790000]);
        // 지운 명부 행의 회원권도 받는 회원 이름이 보인다
        $this->centerUser->delete();

        $this->actingAs($this->admin, 'admin')
            ->json('get', "/api/admin/memberships/{$membership->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.id', $membership->id)
            ->assertJsonPath('data.name', '헬스장 이용권')
            ->assertJsonPath('data.price', 790000)
            ->assertJsonPath('data.refunded_at', null)
            ->assertJsonPath('data.center.name', '스트롱핏 강남점')
            ->assertJsonPath('data.center_user.name', '이*훈');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_회원권_기간을_수정할_수_있다()
    {
        $membership = $this->createMembership('2026-06-01', '2026-06-30', ['name' => '정기 1개월', 'price' => 89000]);

        $this->actingAs($this->admin, 'admin')
            ->json('patch', "/api/admin/memberships/{$membership->id}", [
                'started_on' => '2026-06-05',
                'ended_on' => '2026-07-04',
                'name' => '정기 12개월',
                'price' => 0,
            ])
            ->assertStatus(200)
            ->assertJsonPath('data.started_on', '2026-06-05')
            ->assertJsonPath('data.ended_on', '2026-07-04');

        // 두 날짜만 바꾼다. 이름, 가격은 산 때의 값이다
        $membership->refresh();
        $this->assertEquals(['2026-06-05', '2026-07-04', '정기 1개월', 89000], [$membership->started_on, $membership->ended_on, $membership->name, $membership->price]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_끝나는_날이_시작일보다_앞선_회원권으로_수정할_수_없다()
    {
        $membership = $this->createMembership('2026-06-01', '2026-06-30');

        $this->actingAs($this->admin, 'admin')
            ->json('patch', "/api/admin/memberships/{$membership->id}", ['started_on' => '2026-06-05', 'ended_on' => '2026-06-04'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('ended_on');

        $this->json('patch', "/api/admin/memberships/{$membership->id}", ['started_on' => '2026.06.05', 'ended_on' => '2026-07-04'])->assertStatus(422);
        $this->assertEquals('2026-06-01', $membership->fresh()->started_on);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_회원권을_일괄_삭제할_수_있다()
    {
        $first = $this->createMembership('2026-01-01', '2026-03-31');
        $second = $this->createMembership('2026-04-01', '2026-06-30');
        $kept = $this->createMembership('2026-07-01', '2026-09-30');
        $payment = Payment::factory()->create(['center_user_id' => $this->centerUser->id, 'membership_id' => $first->id]);

        $this->actingAs($this->admin, 'admin')
            ->json('delete', '/api/admin/memberships', ['ids' => [$first->id, $second->id]])
            ->assertStatus(200);

        // soft delete. 결제는 남고 지운 회원권 이름이 보인다
        $this->assertSoftDeleted($first);
        $this->assertSoftDeleted($second);
        $this->assertNotSoftDeleted($kept);
        $this->assertEquals($first->name, $payment->fresh()->membership->name);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_공용_수정으로_회원권을_바꿀_수_없다()
    {
        $membership = $this->createMembership('2026-06-01', '2026-06-30');

        $this->actingAs($this->admin, 'admin')
            ->json('patch', '/api/admin/update', ['model_url' => "/api/admin/memberships/{$membership->id}", 'center_user_id' => $this->other->id])
            ->assertStatus(403)
            ->assertJsonPath('message', '회원권은 회원권 기간 수정에서 바꿔 주세요.');

        $this->assertEquals($this->centerUser->id, $membership->fresh()->center_user_id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_관리자_회원권_API를_쓸_수_없다()
    {
        $owner = $this->gangnam->owner;
        $owner->update(['center_id' => $this->gangnam->id]);

        $this->actingAs($owner)->json('get', '/api/admin/memberships')->assertStatus(401)->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE);
    }
}
