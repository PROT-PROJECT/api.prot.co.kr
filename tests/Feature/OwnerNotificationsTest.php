<?php

namespace Tests\Feature;

use App\Enums\NotificationType;
use App\Jobs\SendPush;
use App\Models\Center;
use App\Services\Notifier;
use Illuminate\Support\Facades\Bus;
use Tests\BaseTestCase;

class OwnerNotificationsTest extends BaseTestCase
{
    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_자기_지점_알림을_보고_읽는다()
    {
        Bus::fake([SendPush::class]);
        $center = Center::factory()->create();
        $center->owner->update(['center_id' => $center->id]);
        $other = Center::factory()->create();
        $other->owner->update(['center_id' => $other->id]);
        Notifier::sendToOwner($center, NotificationType::OWNER_CONSULTATION_REQUESTED, 'PT 상담 신청이 들어왔습니다.', '이지훈');
        Notifier::sendToOwner($center, NotificationType::OWNER_NOTICE_PUBLISHED, '휴관 안내 게시가 완료되었습니다.', $center->name);
        Bus::assertNotDispatched(SendPush::class);

        $data = $this->actingAs($center->owner)->json('get', '/api/owner/notifications')->assertStatus(200)->json('data');
        $this->assertSame(['OWNER_NOTICE_PUBLISHED', 'OWNER_CONSULTATION_REQUESTED'], array_column($data, 'type'));
        $this->assertSame(['/owner/consultations', $center->id], [$data[1]['url'], $data[1]['center_id']]);

        $this->actingAs($center->owner)->json('patch', "/api/owner/notifications/{$data[0]['id']}/read")->assertStatus(200);
        $this->actingAs($center->owner)->json('get', '/api/owner/notifications/summary')->assertJsonPath('data.total_count', 2)->assertJsonPath('data.unread_count', 1);
        $this->actingAs($center->owner)->json('get', '/api/owner/notifications?unread=1')->assertJsonCount(1, 'data');

        $this->actingAs($other->owner)->json('get', '/api/owner/notifications')->assertJsonCount(0, 'data');
        $this->actingAs($other->owner)->json('patch', "/api/owner/notifications/{$data[1]['id']}/read")->assertJsonPath('message', '내 알림만 읽을 수 있습니다.');

        $this->actingAs($center->owner)->json('patch', '/api/owner/notifications/read-all')->assertStatus(200);
        $this->actingAs($center->owner)->json('get', '/api/owner/notifications/summary')->assertJsonPath('data.unread_count', 0);
    }
}
