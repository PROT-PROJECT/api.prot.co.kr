<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Center;
use App\Models\CenterUser;
use App\Models\Owner;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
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

    #[\PHPUnit\Framework\Attributes\Test]
    public function 합의_대기_지점은_연동_요청_문자를_보내지_않는다()
    {
        $center = $this->owner->addCenter(['center_name' => '새 지점', 'business_number' => '1234567890', 'address' => '서울']);
        $centerUser = CenterUser::factory()->create(['center_id' => $center->id, 'user_id' => null]);

        $this->actingAs($this->owner->refresh())->postJson('/api/owner/center-users/link-requests', ['ids' => [$centerUser->id]])
            ->assertJsonFragment(['message' => Center::PROCESSING_AGREEMENT_MESSAGE]);
        $this->assertFalse(Cache::has(CenterUser::getLinkRequestKey($centerUser->id)));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 지점을_잠그기_전에_합의_표시가_취소되면_연결하지_않는다()
    {
        $center = $this->owner->addCenter(['center_name' => '새 지점', 'business_number' => '1234567890', 'address' => '서울']);
        $center->forceFill(['processing_agreed_at' => now()])->save();
        $user = User::factory()->create();
        // 요청이 지점을 읽은 뒤(합의 상태), 회원 행을 잠그는 때에 관리자가 표시를 취소한다
        User::retrieved(fn () => DB::table('centers')->where('id', $center->id)->update(['processing_agreed_at' => null]));

        $this->actingAs($user)->postJson('/api/center-users', ['center_id' => $center->id, 'agrees' => ['third_party' => true]])
            ->assertJsonFragment(['message' => Center::MEMBER_PROCESSING_AGREEMENT_MESSAGE]);
        $this->assertSame(0, CenterUser::query()->count());
    }
}
