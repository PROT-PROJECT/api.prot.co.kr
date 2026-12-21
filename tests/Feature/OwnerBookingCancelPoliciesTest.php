<?php

namespace Tests\Feature;

use App\Enums\PtCancelPolicy;
use App\Models\Center;
use App\Models\Owner;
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
}
