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

/*
 * 관리자 목록 부품(AdminIndex)이 모델과 무관하게 쓰는 공용 엔드포인트.
 * 순서 위/아래(PATCH /admin/sequence)와 목록의 체크박스 토글이 쓰는 필드 직접 수정(PATCH /admin/update).
 * 필드 직접 수정은 모델과 컬럼을 가리지 않으므로 모델이 정한 목록 토글 칸(ADMIN_TOGGLE_FIELDS)에 0, 1 만 받고 관리자 계정은 고치지 않는다.
 * 관리자 토큰이 새면 이 API 하나로 비밀번호, 소유 계정, 센터 대표, 기기 토큰을 바꿔 다른 계정을 넘겨받을 수 있다
 * (마리오부킹에서 먼저 막은 것을 옮겼고, 막을 칸을 나열하던 것을 받을 칸을 정하는 방식으로 바꿨다)
 */
class AdminUtilTest extends BaseTestCase
{
    // BaseTestCase 가 회원을 만들기 전에 표를 만든다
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
        // 큰 값이 먼저인 모델이라 upper 가 목록에서 위에 있다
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

        // 토글 칸이어도 0, 1 이 아니면 받지 않는다. 토글 칸과 같이 보낸 다른 칸도 막는다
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
        // 빠졌거나 배열로 온 model_url 은 서버 오류(500) 대신 찾지 못함으로 돌려준다 (전역 규칙: 규칙 밖에서 받아 쓰는 값은 is_string 으로 확인)
        // 글자여도 /자원/id 모양이 아니면 같다 ('abc', '5', '/')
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
        /*
         * 관리자는 admins 의 계정이라 회원 행(users)에는 관리자 권한 칸이 없다. 관리자 행은 이 API 로 고치지 않는다 (다른_관리자_계정은_바꿀_수_없다).
         * 예전 칸(is_admin)을 보내면 표에 없는 칸이라 Laravel 이 버리고 나머지 수정만 하므로 막지 않고 200 이다
         */
        $user = User::factory()->create();

        $this->json('patch', '/api/admin/update', [
            'model_url' => "/api/admin/users/{$user->id}",
            'is_admin' => 1,
        ])->assertStatus(200)
            ->assertJsonPath('message', '성공적으로 처리되었습니다.');

        // 관리자는 setUp 의 한 명 그대로이고 그 회원으로는 관리자 API 를 쓸 수 없다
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
            // 대상을 못 찾은 403 과 구분한다
            ->assertJsonPath('message', '목록에서 켜고 끄는 값만 바꿀 수 있습니다.');

        $this->assertEquals($this->user->id, $item->fresh()->user_id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 비밀번호는_바꿀_수_없다()
    {
        // 비밀번호가 있는 계정이어야 바뀌지 않은 것을 확인할 수 있다 (회원, 트레이너는 비밀번호가 없다)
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
        // 계정을 가리키는 칸은 계정을 나누며 이름이 바뀌었다 (centers.user_id 가 owner_id). 받을 칸만 정해 두어 새 이름도 막는다
        $owner = Owner::factory()->create();
        $otherOwner = Owner::factory()->create();
        $center = Center::factory()->create(['owner_id' => $owner->id, 'code' => 'KS482']);

        $this->json('patch', '/api/admin/update', [
            'model_url' => "/api/admin/centers/{$center->id}",
            'owner_id' => $otherOwner->id,
        ])->assertStatus(403)
            ->assertJsonPath('message', '목록에서 켜고 끄는 값만 바꿀 수 있습니다.');

        $this->assertEquals($owner->id, $center->fresh()->owner_id);

        // 다른 대표의 지점 목록에 가입 코드와 함께 나오지 않는다
        $this->actingAs($otherOwner)
            ->json('get', '/api/owner/centers')
            ->assertStatus(200)
            ->assertJsonCount(0, 'data');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 기기_토큰과_알림을_다른_계정으로_옮길_수_없다()
    {
        // 옮기면 남의 푸시와 알림이 그 계정으로 간다 (push_tokens, notifications 의 account_type, account_id)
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
        // 지금 센터는 회원 센터 고르기, 트레이너 소속 센터 시트, 대표 헬스장 바꾸기가 정한다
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
