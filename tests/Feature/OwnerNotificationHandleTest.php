<?php

namespace Tests\Feature;

use App\Enums\NotificationType;
use App\Models\Center;
use App\Models\Inquiry;
use App\Services\Notifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\BaseTestCase;

class OwnerNotificationHandleTest extends BaseTestCase
{
    use RefreshDatabase;

    public function test_owner_sees_which_notifications_still_need_work(): void
    {
        $center = Center::factory()->create();
        $owner = $center->owner;
        $owner->update(['center_id' => $center->id]);
        $inquiry = Inquiry::factory()->create(['center_id' => $center->id]);
        Notifier::sendToOwner($center, NotificationType::OWNER_INQUIRY_RECEIVED, '문의', '내용', $inquiry);
        $url = '/api/owner/notifications';

        $this->actingAs($owner)->json('get', $url, ['unhandled' => 1])->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.handle_status', 'TODO');
        $this->actingAs($owner)->json('get', $url . '/summary')->assertOk()->assertJsonPath('data.unhandled_count', 1);

        $inquiry->forceFill(['answered_at' => now()])->save();
        $this->actingAs($owner)->json('get', $url, ['unhandled' => 1])->assertJsonCount(0, 'data');
        $this->actingAs($owner)->json('get', $url)->assertJsonPath('data.0.handle_status', 'DONE');
    }
}
