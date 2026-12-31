<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Center;
use App\Models\CenterUser;
use App\Models\Owner;
use Tests\BaseTestCase;

// 처리위탁 합의 전에는 새 지점에 회원을 등록하지 않는다. 이미 있는 지점은 그대로이고, 관리자가 합의 완료로 표시하면 바로 풀린다
class ProcessingAgreementTest extends BaseTestCase
{
    private Owner $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = Owner::factory()->create();
    }

    private function register(string $contact)
    {
        return $this->actingAs($this->owner->refresh())->postJson('/api/owner/center-users', ['name' => '이지훈', 'contact' => $contact]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 이미_있는_지점은_그대로_회원을_등록한다()
    {
        $center = Center::factory()->create(['owner_id' => $this->owner->id]);
        $this->owner->update(['center_id' => $center->id]);

        $this->register('01011112222')->assertOk();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 새_지점은_합의_완료로_표시해야_회원을_등록한다()
    {
        $center = $this->owner->addCenter(['center_name' => '새 지점', 'business_number' => '1234567890', 'address' => '서울']);
        $admin = Admin::factory()->general()->create();

        $this->register('01011112222')->assertJsonFragment(['message' => Center::PROCESSING_AGREEMENT_MESSAGE]);
        $this->assertSame(0, CenterUser::query()->count());
        $this->actingAs($admin, 'admin')->getJson('/api/admin/processing-agreements')->assertJsonPath('data.0.id', $center->id);

        $this->actingAs($admin, 'admin')->putJson("/api/admin/centers/{$center->id}/processing-agreement", ['agreed' => true])
            ->assertOk()->assertJsonPath('data.processing_agreement_required', true);
        $this->register('01011112222')->assertOk();
        $this->actingAs($admin, 'admin')->getJson('/api/admin/processing-agreements')->assertJsonPath('data', []);
    }
}
