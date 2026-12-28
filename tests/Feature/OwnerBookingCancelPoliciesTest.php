<?php

namespace Tests\Feature;

use App\Enums\PtCancelPolicy;
use App\Models\Notification;
use App\Models\CenterUser;
use App\Models\Center;
use App\Models\Owner;
use App\Models\PtTicket;
use App\Models\User;
use Tests\BaseTestCase;

class OwnerBookingCancelPoliciesTest extends BaseTestCase
{
    private Owner $owner;

    private Center $gangnam;

    private Center $yeoksam;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = Owner::factory()->create(['name' => '박지훈']);
        $this->gangnam = Center::factory()->create(['owner_id' => $this->owner->id, 'name' => '스트롱핏 강남점']);
        $this->yeoksam = Center::factory()->create(['owner_id' => $this->owner->id, 'name' => '스트롱핏 역삼점']);
        $this->owner->update(['center_id' => $this->gangnam->id]);
    }

    private function updateCancelPolicy(array $data)
    {
        return $this->actingAs($this->owner)->json('patch', '/api/owner/center/booking-cancel-policy', $data);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_지금_센터의_PT_예약_취소_기준을_바꾸고_센터_정보에서_본다()
    {
        $this->actingAs($this->owner)->json('get', '/api/owner/center')
            ->assertStatus(200)
            ->assertJsonPath('data.booking_cancel_policy', PtCancelPolicy::PREVIOUS_DAY)
            ->assertJsonPath('data.booking_cancel_hours', null);

        $this->updateCancelPolicy(['booking_cancel_policy' => PtCancelPolicy::HOURS_BEFORE, 'booking_cancel_hours' => 24])
            ->assertStatus(200)
            ->assertJsonPath('data.booking_cancel_policy', PtCancelPolicy::HOURS_BEFORE)
            ->assertJsonPath('data.booking_cancel_hours', 24);
        $this->assertDatabaseHas('centers', ['id' => $this->gangnam->id, 'booking_cancel_policy' => PtCancelPolicy::HOURS_BEFORE, 'booking_cancel_hours' => 24]);

        $this->assertDatabaseHas('centers', ['id' => $this->yeoksam->id, 'booking_cancel_policy' => PtCancelPolicy::PREVIOUS_DAY, 'booking_cancel_hours' => null]);

        $member = User::factory()->create(['center_id' => $this->gangnam->id]);
        $this->actingAs($member)->json('get', '/api/users/me')
            ->assertStatus(200)
            ->assertJsonPath('data.center.booking_cancel_policy', PtCancelPolicy::HOURS_BEFORE)
            ->assertJsonPath('data.center.booking_cancel_hours', 24);

        $this->updateCancelPolicy(['booking_cancel_policy' => PtCancelPolicy::BEFORE_START, 'booking_cancel_hours' => 24])
            ->assertStatus(200)
            ->assertJsonPath('data.booking_cancel_policy', PtCancelPolicy::BEFORE_START)
            ->assertJsonPath('data.booking_cancel_hours', null);
        $this->assertDatabaseHas('centers', ['id' => $this->gangnam->id, 'booking_cancel_policy' => PtCancelPolicy::BEFORE_START, 'booking_cancel_hours' => null]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_빠뜨리거나_고를_수_없는_값으로_PT_예약_취소_기준을_바꿀_수_없다()
    {
        $this->updateCancelPolicy([])->assertStatus(422)->assertJsonValidationErrors(['booking_cancel_policy']);
        $this->updateCancelPolicy(['booking_cancel_policy' => 'SAME_DAY'])->assertStatus(422)->assertJsonValidationErrors(['booking_cancel_policy']);

        $this->updateCancelPolicy(['booking_cancel_policy' => PtCancelPolicy::HOURS_BEFORE])->assertStatus(422)->assertJsonValidationErrors(['booking_cancel_hours']);
        $this->updateCancelPolicy(['booking_cancel_policy' => PtCancelPolicy::HOURS_BEFORE, 'booking_cancel_hours' => 5])->assertStatus(422)->assertJsonValidationErrors(['booking_cancel_hours']);
        $this->updateCancelPolicy(['booking_cancel_policy' => PtCancelPolicy::HOURS_BEFORE, 'booking_cancel_hours' => '24시간'])->assertStatus(422)->assertJsonValidationErrors(['booking_cancel_hours']);

        $this->assertDatabaseHas('centers', ['id' => $this->gangnam->id, 'booking_cancel_policy' => PtCancelPolicy::PREVIOUS_DAY, 'booking_cancel_hours' => null]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표가_아니면_PT_예약_취소_기준을_바꿀_수_없다()
    {
        $member = User::factory()->create(['center_id' => $this->gangnam->id]);

        $this->actingAs($member)->json('patch', '/api/owner/center/booking-cancel-policy', ['booking_cancel_policy' => PtCancelPolicy::BEFORE_START])
            ->assertStatus(401);
        $this->assertDatabaseHas('centers', ['id' => $this->gangnam->id, 'booking_cancel_policy' => PtCancelPolicy::PREVIOUS_DAY]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 이미_산_이용권은_예전_규정을_지키고_새_이용권부터_바뀐_규정이_붙는다()
    {
        $old = PtTicket::factory()->create(['center_id' => $this->gangnam->id]);

        $this->updateCancelPolicy(['booking_cancel_policy' => PtCancelPolicy::HOURS_BEFORE, 'booking_cancel_hours' => 24, 'is_booking_restorable' => false])->assertStatus(200);

        $new = PtTicket::factory()->create(['center_id' => $this->gangnam->id]);
        $this->assertEquals([PtCancelPolicy::PREVIOUS_DAY, null, 1], [$old->refresh()->cancel_policy, $old->cancel_hours, (int) $old->is_restorable]);
        $this->assertEquals([PtCancelPolicy::HOURS_BEFORE, 24, 0], [$new->refresh()->cancel_policy, $new->cancel_hours, (int) $new->is_restorable]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 수업_확인_기한만_바꾸면_회원에게_규정_변경을_알리지_않는다()
    {
        $member = User::factory()->create(['center_id' => $this->gangnam->id]);
        PtTicket::factory()->for(CenterUser::factory()->for($member)->create(['center_id' => $this->gangnam->id]))->create(['center_id' => $this->gangnam->id]);

        $this->updateCancelPolicy(['booking_cancel_policy' => PtCancelPolicy::PREVIOUS_DAY, 'lesson_confirm_hours' => 24])->assertStatus(200);

        $this->assertDatabaseHas('centers', ['id' => $this->gangnam->id, 'lesson_confirm_hours' => 24]);
        $this->assertEquals(0, Notification::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 시행일이_앞날인_규정은_그날부터_적용된다()
    {
        $this->travelTo('2026-05-20 10:00:00');

        $this->updateCancelPolicy(['booking_cancel_policy' => PtCancelPolicy::BEFORE_START, 'effective_on' => '2026-06-01'])
            ->assertStatus(200)
            ->assertJsonPath('data.booking_cancel_policy', PtCancelPolicy::PREVIOUS_DAY)
            ->assertJsonPath('data.booking_cancel_scheduled.effective_on', '2026-06-01');

        $this->travelTo('2026-06-01 00:00:00');

        $this->assertSame(PtCancelPolicy::BEFORE_START, PtTicket::factory()->create(['center_id' => $this->gangnam->id])->cancel_policy);
        $this->actingAs($this->owner->refresh())->json('get', '/api/owner/center')
            ->assertJsonPath('data.booking_cancel_policy', PtCancelPolicy::BEFORE_START)
            ->assertJsonPath('data.booking_cancel_scheduled', null);
        $this->updateCancelPolicy(['booking_cancel_policy' => PtCancelPolicy::BEFORE_START, 'effective_on' => '2026-05-31'])->assertStatus(422);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 기존_이용권은_회원이_동의해야_바뀐_규정이_적용된다()
    {
        $member = User::factory()->create(['center_id' => $this->gangnam->id]);
        $centerUser = CenterUser::factory()->create(['center_id' => $this->gangnam->id, 'user_id' => $member->id]);
        $ticket = PtTicket::factory()->create(['center_id' => $this->gangnam->id, 'center_user_id' => $centerUser->id, 'started_on' => today()->toDateString(), 'expired_on' => today()->addMonth()->toDateString()]);
        $before = $ticket->getCancelPolicy($this->gangnam);

        $this->updateCancelPolicy(['booking_cancel_policy' => PtCancelPolicy::BEFORE_START, 'asks_existing' => true])->assertStatus(422);
        $this->updateCancelPolicy(['booking_cancel_policy' => PtCancelPolicy::BEFORE_START, 'asks_existing' => true, 'change_reason' => '운영 방식 변경'])->assertStatus(200);
        $this->assertSame($before, $ticket->fresh()->getCancelPolicy($this->gangnam));

        $this->actingAs($member)->json('get', '/api/cancel-rule-changes')->assertStatus(200)->assertJsonCount(1, 'data');
        $other = User::factory()->create();
        $this->actingAs($other)->json('patch', "/api/pt-tickets/{$ticket->id}/cancel-rule-change", ['is_agreed' => true])->assertStatus(403);
        $this->actingAs($member)->json('patch', "/api/pt-tickets/{$ticket->id}/cancel-rule-change", ['is_agreed' => true])->assertStatus(200);
        $this->assertSame([PtCancelPolicy::BEFORE_START, null], $ticket->fresh()->getCancelPolicy($this->gangnam));
        $this->json('get', '/api/cancel-rule-changes')->assertJsonCount(0, 'data');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 요청받은_회원은_알림_하나만_받고_규정을_되돌리면_요청이_지워진다()
    {
        $member = User::factory()->create(['center_id' => $this->gangnam->id]);
        $centerUser = CenterUser::factory()->create(['center_id' => $this->gangnam->id, 'user_id' => $member->id]);
        $ticket = PtTicket::factory()->create(['center_id' => $this->gangnam->id, 'center_user_id' => $centerUser->id]);

        $this->updateCancelPolicy(['booking_cancel_policy' => PtCancelPolicy::BEFORE_START, 'asks_existing' => true, 'change_reason' => '운영 방식 변경'])->assertStatus(200);
        $this->assertSame(1, $member->notifications()->count());
        $this->assertNotNull($ticket->fresh()->cancel_change);

        $this->updateCancelPolicy(['booking_cancel_policy' => PtCancelPolicy::PREVIOUS_DAY])->assertStatus(200);
        $this->assertNull($ticket->fresh()->cancel_change);
    }
}
