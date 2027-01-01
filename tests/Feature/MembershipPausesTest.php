<?php

namespace Tests\Feature;

use App\Enums\LessonStatus;
use App\Enums\PaymentStatus;
use App\Enums\PtBookingStatus;
use App\Models\Center;
use App\Models\CenterUser;
use App\Models\CheckIn;
use App\Models\Lesson;
use App\Models\Membership;
use App\Models\MembershipPause;
use App\Models\Notification;
use App\Models\Owner;
use App\Models\Payment;
use App\Models\PtBooking;
use App\Models\PtProduct;
use App\Models\PtTicket;
use Carbon\Carbon;
use Tests\BaseTestCase;

/*
 * 개발 수정 요청서 31, 32쪽: 휴회 신청·승인, 한도, 기간 안 수업 취소
 */
class MembershipPausesTest extends BaseTestCase
{
    private const RULE = ['is_allowed' => 1, 'count' => 1, 'max_days' => 30, 'total_days' => null];

    private Owner $owner;

    private CenterUser $centerUser;

    private Membership $membership;

    private PtTicket $ptTicket;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = Owner::factory()->create();
        $center = Center::factory()->create(['owner_id' => $this->owner->id]);
        $this->owner->update(['center_id' => $center->id]);
        $this->centerUser = CenterUser::factory()->create(['center_id' => $center->id]);
        $this->centerUser->user->update(['center_id' => $center->id]);
        $this->membership = Membership::factory()->for($this->centerUser)->create([
            'center_id' => $center->id, 'started_on' => today()->subMonth()->toDateString(), 'ended_on' => today()->addDays(30)->toDateString(), 'pause_rule' => self::RULE,
        ]);
        $this->ptTicket = PtTicket::factory()->create([
            'center_id' => $center->id, 'center_user_id' => $this->centerUser->id, 'started_on' => today()->subMonth()->toDateString(),
            'expired_on' => today()->addDays(30)->toDateString(), 'lesson_count' => 10, 'pause_rule' => [...self::RULE, 'max_days' => 10],
        ]);
    }

    private function register(int $days)
    {
        return $this->actingAs($this->owner)->json('post', '/api/owner/membership-pauses', [
            'center_user_id' => $this->centerUser->id,
            'started_on' => today()->toDateString(),
            'ended_on' => today()->addDays($days - 1)->toDateString(),
        ]);
    }

    public function test_pt_follows_the_membership_rule(): void
    {
        // PT 의 조건(1회 10일)보다 긴 휴회도 회원권 조건(30일) 안이면 함께 멈춘다
        $this->actingAs($this->owner)->json('get', '/api/owner/membership-pauses', ['center_user_id' => $this->centerUser->id])
            ->assertJsonPath('member_name', $this->centerUser->name);
        $this->actingAs($this->centerUser->user)->json('get', '/api/membership-pauses')->assertJsonCount(1, 'limits');
        $this->register(31)->assertForbidden();
        $this->register(11)->assertOk();
        $this->assertSame(today()->addDays(41)->toDateString(), $this->ptTicket->fresh()->expired_on);
    }

    public function test_pt_cannot_be_paused_without_a_membership(): void
    {
        $this->membership->delete();

        $this->register(5)->assertForbidden();
        $this->assertSame(0, MembershipPause::query()->count());
    }

    public function test_pt_without_period_keeps_its_date_and_count(): void
    {
        $this->ptTicket->update(['expired_on' => PtTicket::NO_END]);
        $lesson = Lesson::factory()->create([
            'center_id' => $this->centerUser->center_id, 'center_user_id' => $this->centerUser->id, 'pt_ticket_id' => $this->ptTicket->id,
            'status' => LessonStatus::SCHEDULED, 'round' => 1, 'scheduled_started_at' => today()->addDays(2)->setTime(10, 0)->format('Y-m-d H:i:s'),
            'scheduled_ended_at' => today()->addDays(2)->setTime(11, 0)->format('Y-m-d H:i:s'),
        ]);

        $this->register(5)->assertOk()->assertJsonCount(1, 'data.tickets');

        $this->assertSame(PtTicket::NO_END, $this->ptTicket->fresh()->expired_on);
        $this->assertSame(LessonStatus::CANCELED, $lesson->fresh()->status);
        $this->assertSame(10, $this->ptTicket->fresh()->getRemainingCount());
    }

    public function test_pt_expiry_counts_the_start_date_as_day_one(): void
    {
        $start = Carbon::parse('2027-01-06');

        $this->assertSame('2027-02-04', PtTicket::getExpiredOn($start, 30, 0));
        $this->assertSame('2027-02-05', PtTicket::getExpiredOn($start, null, 1));
        $this->assertSame(PtTicket::NO_END, PtTicket::getExpiredOn($start, 0, 0));
    }

    public function test_approval_extends_both_tickets_and_cancels_lessons_without_deduction(): void
    {
        $lesson = Lesson::factory()->create([
            'center_id' => $this->centerUser->center_id, 'center_user_id' => $this->centerUser->id, 'pt_ticket_id' => $this->ptTicket->id,
            'status' => LessonStatus::SCHEDULED, 'round' => 1, 'scheduled_started_at' => today()->addDays(2)->setTime(10, 0)->format('Y-m-d H:i:s'),
            'scheduled_ended_at' => today()->addDays(2)->setTime(11, 0)->format('Y-m-d H:i:s'),
        ]);

        $this->register(10)->assertOk()->assertJsonPath('data.status', 'APPROVED');

        $this->assertSame(today()->addDays(40)->toDateString(), $this->membership->fresh()->ended_on);
        $this->assertSame(today()->addDays(40)->toDateString(), $this->ptTicket->fresh()->expired_on);
        $this->assertSame(LessonStatus::CANCELED, $lesson->fresh()->status);
        $this->assertSame(10, $this->ptTicket->fresh()->getRemainingCount());
        $this->assertFalse($this->ptTicket->fresh()->coversDate(today()->toDateString()));
        $this->assertTrue(MembershipPause::isPausedToday($this->centerUser->id));

        // 횟수를 다 썼다
        $this->actingAs($this->owner)->json('get', '/api/owner/membership-pauses/preview', [
            'center_user_id' => $this->centerUser->id, 'started_on' => today()->addDays(15)->toDateString(), 'ended_on' => today()->addDays(16)->toDateString(),
        ])->assertOk()->assertJsonPath('data.rejected_message', "{$this->membership->name}의 휴회 횟수를 모두 썼어요.");
    }

    public function test_approval_cancels_requests_without_a_ticket_but_leaves_paid_ones(): void
    {
        $request = fn (int $days) => PtBooking::factory()->create([
            'center_id' => $this->centerUser->center_id, 'center_user_id' => $this->centerUser->id, 'trainer_id' => $this->ptTicket->trainer_id, 'pt_ticket_id' => null,
            'status' => PtBookingStatus::PENDING, 'scheduled_started_at' => today()->addDays($days)->format('Y-m-d') . ' 10:00:00', 'scheduled_ended_at' => today()->addDays($days)->format('Y-m-d') . ' 11:00:00',
        ]);
        [$unpaid, $paid] = [$request(2), $request(3)];
        $payment = Payment::factory()->create(['center_user_id' => $this->centerUser->id, 'pt_booking_id' => $paid->id]);

        $this->actingAs($this->owner)->json('get', '/api/owner/membership-pauses/preview', [
            'center_user_id' => $this->centerUser->id, 'started_on' => today()->toDateString(), 'ended_on' => today()->addDays(9)->toDateString(),
        ])->assertOk()->assertJsonCount(1, 'data.cancellations');
        $this->register(10)->assertOk();

        $this->assertSame([$unpaid->scheduled_started_at], array_column(MembershipPause::query()->sole()->cancellations, 'scheduled_started_at'));
        $this->assertSame(PtBookingStatus::CANCELED, $unpaid->fresh()->status);
        $this->assertSame(PtBookingStatus::PENDING, $paid->fresh()->status);
        $this->assertSame(PaymentStatus::PAID, $payment->fresh()->status);
    }

    public function test_member_request_waits_and_rejection_keeps_dates(): void
    {
        $form = ['started_on' => today()->toDateString(), 'ended_on' => today()->addDays(4)->toDateString()];
        $this->actingAs($this->centerUser->user)->json('post', '/api/membership-pauses', $form)->assertJsonPath('message', '성공적으로 처리되었습니다.')->assertJsonPath('data.status', 'PENDING');
        $pause = MembershipPause::query()->firstOrFail();

        $this->actingAs($this->owner)->json('post', "/api/owner/membership-pauses/{$pause->id}/reject", ['reason' => '서류가 필요해요'])->assertOk();
        $this->actingAs($this->owner)->json('post', "/api/owner/membership-pauses/{$pause->id}/approve")->assertForbidden();
        $this->assertSame(today()->addDays(30)->toDateString(), $this->membership->fresh()->ended_on);
    }

    public function test_early_release_adds_only_used_days(): void
    {
        $this->register(10)->assertOk();
        $pause = MembershipPause::query()->firstOrFail();

        $this->travel(3)->days();
        $this->actingAs($this->centerUser->user)->json('post', "/api/membership-pauses/{$pause->id}/release")->assertJsonPath('data.days', 3);

        $this->travelBack();
        $this->assertSame(today()->addDays(33)->toDateString(), $this->membership->fresh()->ended_on);
        $this->assertSame(today()->addDays(33)->toDateString(), $this->ptTicket->fresh()->expired_on);
    }

    public function test_ended_pause_is_announced_once_and_early_release_is_not_repeated(): void
    {
        $this->register(3)->assertOk();
        $count = fn () => Notification::query()->where('title', '휴회가 끝났어요')->count();

        $this->travel(3)->days();
        $this->artisan('membership-pauses:notify-ended')->assertSuccessful();
        $this->assertSame(1, $count());

        MembershipPause::query()->update(['released_at' => now()]);
        $this->artisan('membership-pauses:notify-ended')->assertSuccessful();
        $this->assertSame(1, $count());
    }

    public function test_retroactive_registration_needs_reason_and_no_usage(): void
    {
        $form = ['center_user_id' => $this->centerUser->id, 'started_on' => today()->subDays(5)->toDateString(), 'ended_on' => today()->subDays(3)->toDateString()];
        $this->actingAs($this->owner)->json('post', '/api/owner/membership-pauses', $form)->assertStatus(422);

        CheckIn::factory()->create(['center_id' => $this->centerUser->center_id, 'center_user_id' => $this->centerUser->id, 'created_at' => today()->subDays(4)->setTime(9, 0)]);
        $this->actingAs($this->owner)->json('post', '/api/owner/membership-pauses', [...$form, 'retro_reason' => '입원'])->assertForbidden();
        $this->assertSame(0, MembershipPause::query()->count());
    }

    public function test_retroactive_registration_is_held_when_the_withdrawn_members_visits_are_separated(): void
    {
        $form = ['center_user_id' => $this->centerUser->id, 'started_on' => today()->subDays(5)->toDateString(), 'ended_on' => today()->subDays(3)->toDateString(), 'retro_reason' => '입원'];
        // 출석이 분리 보관돼 날짜별로 알 수 없지만 마지막 방문일은 그 기간 안(4일 전)이다
        CheckIn::factory()->at(today()->subDays(4)->setTime(9, 0))->create(['center_id' => $this->centerUser->center_id, 'center_user_id' => $this->centerUser->id, 'created_at' => today()->subDays(4)->setTime(9, 0)]);
        \App\Models\CheckInRetention::separate([$this->centerUser->id]);
        $this->assertSame(0, CheckIn::query()->where('center_user_id', $this->centerUser->id)->count());

        $this->actingAs($this->owner)->json('post', '/api/owner/membership-pauses', $form)->assertForbidden();
        $preview = $this->actingAs($this->owner)->json('get', '/api/owner/membership-pauses/preview', ['center_user_id' => $this->centerUser->id, 'started_on' => $form['started_on'], 'ended_on' => $form['ended_on']])->assertOk();
        $this->assertStringContainsString('분리 보관', (string) $preview->json('data.rejected_message'));
        $this->assertSame(0, MembershipPause::query()->count());

        // 마지막 방문일 다음 날부터 소급하는 건은 이용 기록이 없다고 볼 수 있어 등록된다
        $this->actingAs($this->owner)->json('post', '/api/owner/membership-pauses', [...$form, 'started_on' => today()->subDays(3)->toDateString(), 'ended_on' => today()->subDays(2)->toDateString()])->assertOk();
    }

    public function test_fully_booked_pt_ticket_is_extended_too(): void
    {
        $this->ptTicket->update(['lesson_count' => 1]);
        Lesson::factory()->create([
            'center_id' => $this->centerUser->center_id, 'center_user_id' => $this->centerUser->id, 'pt_ticket_id' => $this->ptTicket->id,
            'status' => LessonStatus::SCHEDULED, 'round' => 1, 'scheduled_started_at' => today()->addDays(2)->setTime(10, 0)->format('Y-m-d H:i:s'),
            'scheduled_ended_at' => today()->addDays(2)->setTime(11, 0)->format('Y-m-d H:i:s'),
        ]);

        $this->register(5)->assertOk();

        $this->assertSame(today()->addDays(35)->toDateString(), $this->ptTicket->fresh()->expired_on);
    }

    public function test_approving_a_past_start_is_held_when_the_member_already_used_it(): void
    {
        $form = ['started_on' => today()->toDateString(), 'ended_on' => today()->addDays(4)->toDateString()];
        $this->actingAs($this->centerUser->user)->json('post', '/api/membership-pauses', $form)->assertOk();
        $pause = MembershipPause::query()->firstOrFail();
        CheckIn::factory()->create(['center_id' => $this->centerUser->center_id, 'center_user_id' => $this->centerUser->id, 'created_at' => now()]);

        $this->travel(2)->days();
        $this->actingAs($this->owner)->json('post', "/api/owner/membership-pauses/{$pause->id}/approve")->assertForbidden();

        $this->travelBack();
        $this->assertSame(today()->addDays(30)->toDateString(), $this->membership->fresh()->ended_on);
    }

    public function test_screens_get_limits_cancellations_and_returned_days(): void
    {
        Lesson::factory()->create([
            'center_id' => $this->centerUser->center_id, 'center_user_id' => $this->centerUser->id, 'pt_ticket_id' => $this->ptTicket->id,
            'status' => LessonStatus::SCHEDULED, 'round' => 1, 'scheduled_started_at' => today()->addDays(2)->setTime(10, 0)->format('Y-m-d H:i:s'),
            'scheduled_ended_at' => today()->addDays(2)->setTime(11, 0)->format('Y-m-d H:i:s'),
        ]);

        $this->actingAs($this->centerUser->user)->json('get', '/api/membership-pauses')->assertOk()->assertJsonCount(1, 'limits');
        $this->register(10)->assertOk();

        $response = $this->actingAs($this->centerUser->user)->json('get', '/api/membership-pauses')->assertOk()
            ->assertJsonCount(1, 'data.0.cancellations')->assertJsonPath('limits.0.used_count', 1);
        $pauseId = $response->json('data.0.id');

        $this->actingAs($this->centerUser->user)->json('post', "/api/membership-pauses/{$pauseId}/release")->assertOk()
            ->assertJsonPath('data.returned_days', 10)->assertJsonPath('data.released_on', today()->toDateString());
    }

    public function test_pt_issued_after_an_approved_pause_gets_the_blocked_days_and_release_returns_what_is_left(): void
    {
        $this->register(5)->assertOk();
        $trainer = $this->ptTicket->trainer;
        $booking = PtBooking::factory()->create([
            'center_id' => $this->centerUser->center_id, 'center_user_id' => $this->centerUser->id, 'trainer_id' => $trainer->id, 'pt_ticket_id' => null,
            'status' => PtBookingStatus::PENDING, 'scheduled_started_at' => today()->addDays(6)->format('Y-m-d') . ' 10:00:00', 'scheduled_ended_at' => today()->addDays(6)->format('Y-m-d') . ' 11:00:00',
        ]);
        $product = PtProduct::factory()->create(['center_id' => $this->centerUser->center_id, 'trainer_id' => $trainer->id, 'valid_days' => 30, 'valid_months' => 0]);

        $ticket = PtTicket::createForBooking($booking, $product, now());
        $this->assertSame(today()->addDays(34)->toDateString(), $ticket->fresh()->expired_on);

        // 해제하면 기간 밖이 되는 수업이 있으면 아무것도 바꾸지 않는다
        $lesson = Lesson::factory()->create([
            'center_id' => $this->centerUser->center_id, 'center_user_id' => $this->centerUser->id, 'pt_ticket_id' => $ticket->id,
            'status' => LessonStatus::SCHEDULED, 'round' => 1, 'scheduled_started_at' => today()->addDays(33)->format('Y-m-d') . ' 10:00:00',
            'scheduled_ended_at' => today()->addDays(33)->format('Y-m-d') . ' 11:00:00',
        ]);
        $pause = MembershipPause::query()->firstOrFail();
        $rejected = $this->actingAs($this->centerUser->user)->json('post', "/api/membership-pauses/{$pause->id}/release")->assertForbidden()->json('message');
        // 새 만료일과 걸리는 예약의 일시, 항목을 알려 준다
        $expiry = today()->addDays(29)->format('n월 j일');
        $this->assertStringStartsWith('휴회를 끝내기 전에 예약을 확인해 주세요.', $rejected);
        $this->assertStringContainsString(' 10:00 ' . $ticket->name . ' 수업 (새 만료일 ' . $expiry . ')', $rejected);
        $this->assertStringContainsString(today()->addDays(33)->format('n월 j일'), $rejected);
        $this->assertSame(today()->addDays(34)->toDateString(), $ticket->fresh()->expired_on);
        $this->assertSame(today()->addDays(35)->toDateString(), $this->membership->fresh()->ended_on);
        $this->assertNull($pause->fresh()->released_at);

        // 새 만료일 당일 예약은 걸리지 않는다
        $lesson->update(['scheduled_started_at' => today()->addDays(29)->format('Y-m-d') . ' 10:00:00', 'scheduled_ended_at' => today()->addDays(29)->format('Y-m-d') . ' 11:00:00']);
        $this->actingAs($this->centerUser->user)->json('post', "/api/membership-pauses/{$pause->id}/release")->assertOk();
        $this->assertSame(today()->addDays(29)->toDateString(), $ticket->fresh()->expired_on);
    }

    public function test_a_day_product_reaches_only_as_far_as_its_period(): void
    {
        $this->assertSame(today()->toDateString(), MembershipPause::getExpiryIfIssuedToday($this->centerUser->id, 1, 0));
        $this->register(1)->assertOk();
        $this->assertSame(today()->addDay()->toDateString(), MembershipPause::getExpiryIfIssuedToday($this->centerUser->id, 1, 0));
        $this->assertSame(PtTicket::NO_END, MembershipPause::getExpiryIfIssuedToday($this->centerUser->id, 0, 0));
    }

    public function test_pt_bought_after_the_pause_starts_does_not_block_the_approval(): void
    {
        $this->ptTicket->update(['started_on' => today()->addDays(2)->toDateString()]);

        $this->register(5)->assertOk();
        $this->assertSame(today()->addDays(33)->toDateString(), $this->ptTicket->fresh()->expired_on);
    }
}
