<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Center;
use App\Models\Notification;
use App\Models\Owner;
use App\Models\PushToken;
use App\Models\Trainer;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Tests\BaseTestCase;
use Tests\Models\DescendingOrderedItem;
use Tests\Models\OrderedItem;

class AdminUtilTest extends BaseTestCase
{
    protected function afterRefreshingDatabase()
    {
        OrderedItem::createTable();
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs($this->admin, 'admin');
    }

    protected function tearDown(): void
    {
        OrderedItem::clearRows();

        parent::tearDown();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_공용_엔드포인트로_순서를_바꾼다()
    {
        $upper = DescendingOrderedItem::create(['order' => 2]);
        $lower = DescendingOrderedItem::create(['order' => 1]);

        $this->json('patch', '/api/admin/sequence', [
            'model_url' => "/api/admin/descending-ordered-items/{$lower->id}",
            'direction' => 'up',
        ])->assertStatus(200);

        $this->assertEquals(2, $lower->fresh()->order);
        $this->assertEquals(1, $upper->fresh()->order);

        $this->json('patch', '/api/admin/sequence', [
            'model_url' => "/api/admin/descending-ordered-items/{$lower->id}",
            'direction' => 'down',
        ])->assertStatus(200);

        $this->assertEquals(1, $lower->fresh()->order);
        $this->assertEquals(2, $upper->fresh()->order);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 작은_값이_먼저인_모델은_위로_올리면_더_작은_순서와_바꾼다()
    {
        $upper = OrderedItem::create(['order' => 1]);
        $lower = OrderedItem::create(['order' => 2]);

        $this->json('patch', '/api/admin/sequence', [
            'model_url' => "/api/admin/ordered-items/{$lower->id}",
            'direction' => 'up',
        ])->assertStatus(200);

        $this->assertEquals(1, $lower->fresh()->order);
        $this->assertEquals(2, $upper->fresh()->order);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 목록의_체크박스_값은_바꿀_수_있다()
    {
        $item = OrderedItem::create(['is_active' => 0]);

        $this->json('patch', '/api/admin/update', [
            'model_url' => "/api/admin/ordered-items/{$item->id}",
            'is_active' => 1,
        ])->assertStatus(200);

        $this->assertEquals(1, $item->fresh()->is_active);

        foreach ([['is_active' => 'yes'], ['is_active' => 0, 'title' => '바꾼 제목']] as $fields) {
            $this->json('patch', '/api/admin/update', ['model_url' => "/api/admin/ordered-items/{$item->id}", ...$fields])
                ->assertStatus(403)
                ->assertJsonPath('message', '목록에서 켜고 끄는 값만 바꿀 수 있습니다.');
        }

        $this->assertEquals([1, null], [$item->fresh()->is_active, $item->fresh()->title]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대상_주소가_글자가_아니면_대상을_찾지_못한다()
    {
        foreach ([[], ['model_url' => ['/api/admin/ordered-items/1']], ['model_url' => 1], ['model_url' => 'abc'], ['model_url' => '5'], ['model_url' => '/']] as $body) {
            foreach (['/api/admin/update', '/api/admin/sequence'] as $uri) {
                $this->json('patch', $uri, [...$body, 'is_active' => 1])
                    ->assertStatus(403)
                    ->assertJsonPath('message', '대상을 찾을 수 없습니다.');
            }
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원을_관리자로_만들_수_없다()
    {
        $user = User::factory()->create();

        $this->json('patch', '/api/admin/update', [
            'model_url' => "/api/admin/users/{$user->id}",
            'is_admin' => 1,
        ])->assertStatus(200)
            ->assertJsonPath('message', '성공적으로 처리되었습니다.');

        $this->assertDatabaseCount('admins', 1);
        $this->assertDatabaseHas('admins', ['id' => $this->admin->id]);
        $this->actingAs($user)->json('get', '/api/admin/admins/me')->assertStatus(401);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 다른_관리자_계정은_바꿀_수_없다()
    {
        $otherAdmin = Admin::factory()->create(['email' => 'other-admin@test.com']);

        $this->json('patch', '/api/admin/update', [
            'model_url' => "/api/admin/admins/{$otherAdmin->id}",
            'email' => 'changed@test.com',
        ])->assertStatus(403)
            ->assertJsonPath('message', '관리자 계정은 이 방법으로 수정할 수 없습니다.');

        $this->assertEquals('other-admin@test.com', $otherAdmin->fresh()->email);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 소유_회원을_다른_계정으로_옮길_수_없다()
    {
        $item = OrderedItem::create(['user_id' => $this->user->id]);

        $this->json('patch', '/api/admin/update', [
            'model_url' => "/api/admin/ordered-items/{$item->id}",
            'user_id' => $this->other->id,
        ])->assertStatus(403)
            ->assertJsonPath('message', '목록에서 켜고 끄는 값만 바꿀 수 있습니다.');

        $this->assertEquals($this->user->id, $item->fresh()->user_id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 비밀번호는_바꿀_수_없다()
    {
        $owner = Owner::factory()->create();

        $this->json('patch', '/api/admin/update', [
            'model_url' => "/api/admin/owners/{$owner->id}",
            'password' => 'changed123!',
        ])->assertStatus(403);

        $this->assertTrue(Hash::check('1234', $owner->fresh()->password));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 센터_대표를_다른_대표로_바꿀_수_없다()
    {
        $owner = Owner::factory()->create();
        $otherOwner = Owner::factory()->create();
        $center = Center::factory()->create(['owner_id' => $owner->id, 'code' => 'KS482']);

        $this->json('patch', '/api/admin/update', [
            'model_url' => "/api/admin/centers/{$center->id}",
            'owner_id' => $otherOwner->id,
        ])->assertStatus(403)
            ->assertJsonPath('message', '목록에서 켜고 끄는 값만 바꿀 수 있습니다.');

        $this->assertEquals($owner->id, $center->fresh()->owner_id);

        $this->actingAs($otherOwner)
            ->json('get', '/api/owner/centers')
            ->assertStatus(200)
            ->assertJsonCount(0, 'data');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 기기_토큰과_알림을_다른_계정으로_옮길_수_없다()
    {
        $trainer = Trainer::factory()->create();
        $pushToken = PushToken::factory()->for($this->user, 'account')->create();
        $notification = Notification::factory()->for($this->user, 'account')->create();

        $cases = [
            "/api/admin/push-tokens/{$pushToken->id}" => ['account_id' => $this->other->id],
            "/api/admin/notifications/{$notification->id}" => ['account_type' => $trainer->getMorphClass(), 'account_id' => $trainer->id],
        ];

        foreach ($cases as $modelUrl => $fields) {
            $this->json('patch', '/api/admin/update', ['model_url' => $modelUrl, ...$fields])
                ->assertStatus(403)
                ->assertJsonPath('message', '목록에서 켜고 끄는 값만 바꿀 수 있습니다.');
        }

        $this->assertTrue($pushToken->fresh()->account->is($this->user));
        $this->assertTrue($notification->fresh()->account->is($this->user));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 계정의_지금_센터를_바꿀_수_없다()
    {
        $center = Center::factory()->create();
        $otherCenter = Center::factory()->create();
        $accounts = [
            'users' => User::factory()->create(['center_id' => $center->id]),
            'trainers' => Trainer::factory()->create(['center_id' => $center->id]),
            'owners' => Owner::query()->findOrFail($center->owner_id),
        ];
        $accounts['owners']->update(['center_id' => $center->id]);

        foreach ($accounts as $resource => $account) {
            $this->json('patch', '/api/admin/update', [
                'model_url' => "/api/admin/{$resource}/{$account->id}",
                'center_id' => $otherCenter->id,
            ])->assertStatus(403)
                ->assertJsonPath('message', '목록에서 켜고 끄는 값만 바꿀 수 있습니다.');

            $this->assertEquals($center->id, $account->fresh()->center_id, $resource);
        }
    }
}
