<?php

namespace Tests\Feature;

use App\Http\Resources\TrainerResource;
use App\Models\Center;
use App\Models\Owner;
use App\Models\Trainer;
use App\Models\User;
use App\Utils\Constants;
use App\Utils\StringUtils;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Tests\BaseTestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

class UsersTest extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->logout();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 토큰_없이는_내_정보를_조회할_수_없다()
    {
        $this->json('get', '/api/users/me')->assertStatus(401);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 로그인한_사람은_로그아웃할_수_있다()
    {
        $accounts = [
            ['/api/logout', '/api/users/me', User::factory()->create()],
            ['/api/trainer/logout', '/api/trainer/trainers/me', Trainer::factory()->create()],
            ['/api/owner/logout', '/api/owner/owners/me', Owner::factory()->create()],
        ];

        foreach ($accounts as [$logoutUri, $meUri, $account]) {
            $headers = ['Authorization' => 'Bearer ' . JWTAuth::fromUser($account)];

            $this->json('post', $logoutUri, [], $headers)->assertStatus(200);

            $this->forgetLogin()
                ->json('get', $meUri, [], $headers)
                ->assertStatus(401);

            $this->forgetLogin();
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 로그인하지_않으면_로그아웃할_수_없다()
    {
        $this->json('post', '/api/logout')
            ->assertStatus(401)
            ->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 로그인한_사람은_내_정보를_조회할_수_있다()
    {
        $center = Center::factory()->create();
        $user = User::factory()->create(['center_id' => $center->id]);

        $this->actingAs($user)
            ->json('get', '/api/users/me')
            ->assertStatus(200)
            ->assertJsonPath('data.id', $user->id)
            ->assertJsonPath('data.center.id', $center->id)
            ->assertJsonPath('data.center.name', $center->name);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_역할을_조회할_수_있다()
    {
        $accounts = [
            '/api/users/me' => User::factory()->create(),
            '/api/trainer/trainers/me' => Trainer::factory()->create(),
            '/api/owner/owners/me' => Owner::factory()->create(),
        ];

        foreach ($accounts as $uri => $account) {
            $this->actingAs($account)
                ->json('get', $uri)
                ->assertStatus(200)
                ->assertJsonPath('data.id', $account->id)
                ->assertJsonMissingPath('data.role');

            foreach (array_diff(array_keys($accounts), [$uri]) as $otherUri) {
                $this->json('get', $otherUri)->assertStatus(401);
            }
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_이름과_닉네임을_조회할_수_있다()
    {
        $user = User::factory()->create(['name' => '이지훈', 'nickname' => null]);

        $this->actingAs($user)
            ->json('get', '/api/users/me')
            ->assertJsonPath('data.name', '이지훈')
            ->assertJsonPath('data.nickname', null);

        $user->update(['nickname' => '지훈']);

        $this->json('get', '/api/users/me')->assertJsonPath('data.nickname', '지훈');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_휴대폰_번호를_조회할_수_있다()
    {
        $user = User::factory()->create(['contact' => '010-1234-5678']);

        $this->actingAs($user)
            ->json('get', '/api/users/me')
            ->assertJsonPath('data.contact', '01012345678');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_마케팅_동의_시각을_조회할_수_있다()
    {
        $agreed = User::factory()->create(['marketing_agreed_at' => '2026-11-01 10:00:00']);
        $notAgreed = User::factory()->create(['marketing_agreed_at' => null]);

        $this->actingAs($agreed)->json('get', '/api/users/me')->assertJsonPath('data.marketing_agreed_at', '2026-11-01 10:00:00');
        $this->actingAs($notAgreed)->json('get', '/api/users/me')->assertJsonPath('data.marketing_agreed_at', null);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_지금_센터를_조회할_수_있다()
    {
        $center = Center::factory()->create();
        $user = User::factory()->create(['center_id' => $center->id]);

        $this->actingAs($user)
            ->json('get', '/api/users/me')
            ->assertJsonPath('data.center_id', $center->id)
            ->assertJsonPath('data.center.id', $center->id);

        $this->actingAs(User::factory()->create(['center_id' => null]))
            ->json('get', '/api/users/me')
            ->assertJsonPath('data.center_id', null)
            ->assertJsonPath('data.center', null);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_회원은_센터_가입_코드를_조회할_수_없다()
    {
        $center = Center::factory()->create();
        $user = User::factory()->create(['center_id' => $center->id]);

        $this->actingAs($user)
            ->json('get', '/api/users/me')
            ->assertStatus(200)
            ->assertJsonPath('data.center.id', $center->id)
            ->assertJsonMissingPath('data.center.code')
            ->assertJsonMissingPath('data.center.business_number');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_대표와_id가_같은_회원은_그_대표_센터의_가입_코드를_조회할_수_없다()
    {
        $owner = Owner::factory()->create();
        $center = Center::factory()->create(['owner_id' => $owner->id]);
        $this->user->update(['center_id' => $center->id]);
        $this->assertEquals($owner->id, $this->user->id);

        $this->actingAs($this->user)
            ->json('get', '/api/users/me')
            ->assertStatus(200)
            ->assertJsonPath('data.center.id', $center->id)
            ->assertJsonMissingPath('data.center.code')
            ->assertJsonMissingPath('data.center.business_number')
            ->assertJsonMissingPath('data.center.created_at');

        $centers = $this->json('get', '/api/centers')->assertStatus(200)->json('data');
        $listedCenter = collect($centers)->firstWhere('id', $center->id);
        $this->assertArrayNotHasKey('code', $listedCenter);
        $this->assertArrayNotHasKey('business_number', $listedCenter);

        $this->json('get', "/api/centers/{$center->id}")
            ->assertStatus(200)
            ->assertJsonMissingPath('data.code')
            ->assertJsonMissingPath('data.business_number');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_대표는_자기_센터_가입_코드를_조회할_수_있다()
    {
        $owner = Owner::factory()->create();
        $center = Center::factory()->create(['owner_id' => $owner->id]);
        $owner->update(['center_id' => $center->id]);

        $response = $this->actingAs($owner)
            ->json('get', '/api/owner/owners/me')
            ->assertStatus(200)
            ->assertJsonPath('data.center.code', $center->code)
            ->assertJsonPath('data.center.business_number', $center->business_number);

        $this->assertNotNull($response->json('data.center.created_at'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_트레이너_코드는_트레이너_본인만_조회할_수_있다()
    {
        $trainer = Trainer::factory()->create();

        $this->actingAs($trainer)
            ->json('get', '/api/trainer/trainers/me')
            ->assertJsonPath('data.trainer_code', $trainer->trainer_code);

        $this->actingAs(User::factory()->create())
            ->json('get', '/api/users/me')
            ->assertStatus(200)
            ->assertJsonMissingPath('data.trainer_code');

        $this->assertEquals($trainer->id, $this->user->id);
        $this->actingAs($this->user);
        $this->assertArrayNotHasKey('trainer_code', TrainerResource::make($trainer)->resolve(Request::create('/api/trainers/' . $trainer->id)));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_닉네임을_정할_수_있다()
    {
        $user = User::factory()->create(['nickname' => null]);

        $this->actingAs($user)
            ->json('patch', '/api/users/me', ['nickname' => '지훈'])
            ->assertStatus(200)
            ->assertJsonPath('data.id', $user->id)
            ->assertJsonPath('data.nickname', '지훈');

        $this->assertEquals('지훈', $user->fresh()->nickname);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 닉네임은_20자를_넘을_수_없다()
    {
        $user = User::factory()->create(['nickname' => null]);

        $this->actingAs($user)
            ->json('patch', '/api/users/me', ['nickname' => str_repeat('가', 21)])
            ->assertStatus(422)
            ->assertJsonValidationErrors('nickname');

        $this->assertNull($user->fresh()->nickname);

        $this->json('patch', '/api/users/me', ['nickname' => str_repeat('가', 20)])->assertStatus(200);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_회원_닉네임_API를_쓸_수_없다()
    {
        $trainer = Trainer::factory()->create();
        $sameIdUser = User::query()->findOrFail($trainer->id);

        $this->actingAs($trainer)
            ->json('patch', '/api/users/me', ['nickname' => '민수'])
            ->assertStatus(401);

        $this->assertNotEquals('민수', $sameIdUser->fresh()->nickname);

        $this->actingAs(Owner::factory()->create())
            ->json('patch', '/api/users/me', ['nickname' => '지훈'])
            ->assertStatus(401)
            ->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원이_처음_정하는_닉네임은_바꾼_시각을_남기지_않는다()
    {
        $this->travelTo(Carbon::parse('2026-05-13 10:00:00'));
        $user = User::factory()->create(['nickname' => null]);

        $this->actingAs($user)->json('patch', '/api/users/me', ['nickname' => '지훈'])->assertStatus(200);
        $this->assertNull($user->fresh()->nickname_changed_at);

        $this->json('patch', '/api/users/me', ['nickname' => '헬린이'])
            ->assertStatus(200)
            ->assertJsonPath('data.nickname', '헬린이');
        $this->assertEquals(['헬린이', '2026-05-13 10:00:00'], [$user->fresh()->nickname, $user->fresh()->nickname_changed_at]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_닉네임을_바꾼_뒤_바로_다시_바꿀_수_있다()
    {
        $this->travelTo(Carbon::parse('2026-05-13 10:00:01'));
        $user = User::factory()->create(['nickname' => '헬린이', 'nickname_changed_at' => '2026-05-13 10:00:00']);

        $this->actingAs($user)->json('patch', '/api/users/me', ['nickname' => '지훈'])
            ->assertStatus(200)
            ->assertJsonPath('data.nickname', '지훈');
        $this->assertEquals(['지훈', '2026-05-13 10:00:01'], [$user->fresh()->nickname, $user->fresh()->nickname_changed_at]);

        $this->travelTo(Carbon::parse('2026-05-13 10:00:02'));
        $this->json('patch', '/api/users/me', ['nickname' => '헬스왕'])
            ->assertStatus(200)
            ->assertJsonPath('data.nickname', '헬스왕');
        $this->assertEquals(['헬스왕', '2026-05-13 10:00:02'], [$user->fresh()->nickname, $user->fresh()->nickname_changed_at]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원이_같은_닉네임을_다시_보내면_바꾼_것으로_보지_않는다()
    {
        $this->travelTo(Carbon::parse('2026-05-15 10:00:00'));
        $user = User::factory()->create(['nickname' => '헬린이', 'nickname_changed_at' => '2026-05-13 10:00:00']);

        $this->actingAs($user)->json('patch', '/api/users/me', ['nickname' => '헬린이'])
            ->assertStatus(200)
            ->assertJsonPath('data.nickname', '헬린이');
        $this->assertEquals('2026-05-13 10:00:00', $user->fresh()->nickname_changed_at);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에_닉네임을_다시_바꿀_수_있는_시각을_내려주지_않는다()
    {
        $user = User::factory()->create(['nickname' => '헬린이', 'nickname_changed_at' => now()->format('Y-m-d H:i:s')]);

        $this->assertArrayNotHasKey('nickname_changeable_at', $this->actingAs($user)->json('get', '/api/users/me')->assertStatus(200)->json('data'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자가_고친_닉네임은_회원이_바꾼_시각으로_남기지_않는다()
    {
        $this->travelTo(Carbon::parse('2026-05-15 10:00:00'));
        $user = User::factory()->create(['nickname' => '헬린이', 'nickname_changed_at' => '2026-05-13 10:00:00']);

        $this->actingAs($this->admin, 'admin')->json('patch', "/api/admin/users/{$user->id}", ['name' => $user->name, 'nickname' => '운영자수정'])
            ->assertStatus(200)
            ->assertJsonPath('data.nickname', '운영자수정');

        $this->assertEquals(['운영자수정', '2026-05-13 10:00:00'], [$user->fresh()->nickname, $user->fresh()->nickname_changed_at]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_사용자_목록을_역할로_걸러_조회할_수_있다()
    {
        $secondOwner = Owner::factory()->create(['name' => '나대표']);
        $firstOwner = Owner::factory()->create(['name' => '가대표']);
        $user = User::factory()->create(['name' => '다회원', 'nickname' => '검색대상닉네임', 'contact' => '01055663344']);

        $this->actingAs($this->admin, 'admin');

        $items = $this->json('get', '/api/admin/owners')->assertStatus(200)->json('data');
        $this->assertEqualsCanonicalizing([$firstOwner->id, $secondOwner->id], collect($items)->pluck('id')->all());

        $items = $this->json('get', '/api/admin/users')->assertStatus(200)->json('data');
        $this->assertEqualsCanonicalizing([$this->user->id, $this->other->id, $user->id], collect($items)->pluck('id')->all());

        $items = $this->json('get', '/api/admin/owners', ['order_by' => 'name', 'order_direction' => 'asc'])->json('data');
        $this->assertEquals([$firstOwner->id, $secondOwner->id], collect($items)->pluck('id')->all());
        $this->json('get', '/api/admin/users', ['order_by' => 'password'])->assertStatus(422);
        $this->json('get', '/api/admin/owners', ['order_by' => 'password'])->assertStatus(422);

        foreach (['검색대상', '010-5566-3344'] as $word) {
            $items = $this->json('get', '/api/admin/users', ['word' => $word])->json('data');
            $this->assertEquals([$user->id], collect($items)->pluck('id')->all(), $word);
        }

        $center = Center::factory()->create();
        $centerUser = User::factory()->create(['center_id' => $center->id]);
        $items = $this->json('get', '/api/admin/users', ['center_id' => $center->id])->json('data');
        $this->assertEquals([$centerUser->id], collect($items)->pluck('id')->all());

        $this->assertCount(2, $this->json('get', '/api/admin/users', ['per_page' => 2])->json('data'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_사용자_상세를_조회할_수_있다()
    {
        $trainer = Trainer::factory()->create();
        $owner = Owner::factory()->create();
        $center = Center::factory()->create(['owner_id' => $owner->id]);
        $owner->update(['center_id' => $center->id]);

        $user = User::factory()->create(['center_id' => $center->id, 'marketing_agreed_at' => '2026-11-01 10:00:00']);

        $this->actingAs($this->admin, 'admin');

        $this->json('get', "/api/admin/users/{$user->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.id', $user->id)
            ->assertJsonPath('data.contact', StringUtils::maskContact($user->contact))
            ->assertJsonPath('data.marketing_agreed_at', '2026-11-01 10:00:00')
            ->assertJsonPath('data.center.id', $center->id);

        $this->json('get', "/api/admin/trainers/{$trainer->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.id', $trainer->id)
            ->assertJsonPath('data.contact', $trainer->contact)
            ->assertJsonPath('data.trainer_code', $trainer->trainer_code);

        $this->json('get', "/api/admin/owners/{$owner->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.contact', $owner->contact)
            ->assertJsonPath('data.email', $owner->email)
            ->assertJsonPath('data.center.code', $center->code);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_사용자_이름은_두고_닉네임만_고칠_수_있다()
    {
        $user = User::factory()->create(['name' => '이지훈', 'nickname' => '지훈', 'contact' => '01012345678']);

        $this->actingAs($this->admin, 'admin')
            ->json('patch', "/api/admin/users/{$user->id}", [
                'name' => '이지훈2',
                'nickname' => '헬린이',
                'contact' => '01099998888',
            ])
            ->assertStatus(200)
            ->assertJsonPath('data.name', '이*훈')
            ->assertJsonPath('data.nickname', '헬린이');

        $user->refresh();
        $this->assertEquals('이지훈', $user->name);
        $this->assertEquals('헬린이', $user->nickname);
        $this->assertEquals('01012345678', $user->contact);

        $this->json('patch', "/api/admin/users/{$user->id}", ['nickname' => str_repeat('가', 21)])->assertStatus(422)->assertJsonValidationErrors('nickname');
        $this->assertEquals('헬린이', $user->fresh()->nickname);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_사용자를_여럿_탈퇴_처리할_수_있다()
    {
        $withdrawnUsers = User::factory()->count(2)->create();
        $keptUser = User::factory()->create();

        $this->actingAs($this->admin, 'admin')
            ->json('delete', '/api/admin/users', ['ids' => $withdrawnUsers->pluck('id')->all()])
            ->assertStatus(200);

        $withdrawnUsers->each(fn (User $user) => $this->assertSoftDeleted($user));
        $this->assertNotSoftDeleted($keptUser);

        $contact = $withdrawnUsers->first()->contact;
        $this->logout()->verifyContact($contact);

        $this->json('post', '/api/sign-in', ['contact' => $contact])
            ->assertStatus(200)
            ->assertJsonPath('data.result', 'withdrawn');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자가_아니면_사용자_목록을_조회할_수_없다()
    {
        foreach ([User::factory()->create(), Owner::factory()->create(), Trainer::factory()->create()] as $account) {
            foreach (['/api/admin/users', '/api/admin/trainers', '/api/admin/owners'] as $uri) {
                $this->actingAs($account)
                    ->json('get', $uri)
                    ->assertStatus(401)
                    ->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE);
            }
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_트레이너_목록을_걸러_조회할_수_있다()
    {
        $center = Center::factory()->create();
        $secondTrainer = Trainer::factory()->create(['name' => '나트레이너', 'center_id' => $center->id]);
        $firstTrainer = Trainer::factory()->create(['name' => '가트레이너', 'contact' => '01055663344', 'trainer_code' => 'MS941']);
        User::factory()->create(['name' => '가회원']);

        $this->actingAs($this->admin, 'admin');

        $items = $this->json('get', '/api/admin/trainers')->assertStatus(200)->json('data');
        $this->assertEqualsCanonicalizing([$firstTrainer->id, $secondTrainer->id], collect($items)->pluck('id')->all());

        $items = $this->json('get', '/api/admin/trainers', ['order_by' => 'name', 'order_direction' => 'asc'])->json('data');
        $this->assertEquals([$firstTrainer->id, $secondTrainer->id], collect($items)->pluck('id')->all());
        $this->json('get', '/api/admin/trainers', ['order_by' => 'contact'])->assertStatus(422);

        foreach (['가트레이너', '010-5566-3344', 'MS941'] as $word) {
            $items = $this->json('get', '/api/admin/trainers', ['word' => $word])->json('data');
            $this->assertEquals([$firstTrainer->id], collect($items)->pluck('id')->all(), $word);
        }

        $items = $this->json('get', '/api/admin/trainers', ['center_id' => $center->id])->json('data');
        $this->assertEquals([$secondTrainer->id], collect($items)->pluck('id')->all());

        $this->assertCount(1, $this->json('get', '/api/admin/trainers', ['per_page' => 1])->json('data'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_트레이너_이름을_고칠_수_있다()
    {
        $trainer = Trainer::factory()->create(['name' => '김민수', 'contact' => '01012345678', 'trainer_code' => 'MS941']);

        $this->actingAs($this->admin, 'admin')
            ->json('patch', "/api/admin/trainers/{$trainer->id}", ['name' => '김민수2', 'contact' => '01099998888', 'trainer_code' => 'AB234'])
            ->assertStatus(200)
            ->assertJsonPath('data.name', '김민수2');

        $trainer->refresh();
        $this->assertEquals(['김민수2', '01012345678', 'MS941'], [$trainer->name, $trainer->contact, $trainer->trainer_code]);

        $this->json('patch', "/api/admin/trainers/{$trainer->id}", [])->assertStatus(422);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_트레이너를_여럿_탈퇴_처리할_수_있다()
    {
        $withdrawnTrainers = Trainer::factory()->count(2)->create();
        $keptTrainer = Trainer::factory()->create();
        $sameIdUser = User::query()->findOrFail($withdrawnTrainers->first()->id);

        $this->actingAs($this->admin, 'admin')
            ->json('delete', '/api/admin/trainers', ['ids' => $withdrawnTrainers->pluck('id')->all()])
            ->assertStatus(200);

        $withdrawnTrainers->each(fn (Trainer $trainer) => $this->assertSoftDeleted($trainer));
        $this->assertNotSoftDeleted($keptTrainer);
        $this->assertNotSoftDeleted($sameIdUser);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_대표_목록을_걸러_조회할_수_있다()
    {
        $center = Center::factory()->create();
        $secondOwner = Owner::factory()->create(['name' => '나대표', 'center_id' => $center->id]);
        $firstOwner = Owner::factory()->create(['name' => '가대표', 'contact' => '01055663344', 'email' => 'first-owner@naver.com']);
        User::factory()->create(['name' => '가회원']);

        $this->actingAs($this->admin, 'admin');

        foreach (['가대표', '010-5566-3344', 'first-owner'] as $word) {
            $items = $this->json('get', '/api/admin/owners', ['word' => $word])->assertStatus(200)->json('data');
            $this->assertEquals([$firstOwner->id], collect($items)->pluck('id')->all(), $word);
        }
        $this->assertCount(0, $this->json('get', '/api/admin/owners', ['word' => '가회원'])->json('data'));

        $items = $this->json('get', '/api/admin/owners', ['center_id' => $center->id])->json('data');
        $this->assertEquals([$secondOwner->id], collect($items)->pluck('id')->all());

        $this->assertCount(1, $this->json('get', '/api/admin/owners', ['per_page' => 1])->json('data'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_대표_이름을_고칠_수_있다()
    {
        $owner = Owner::factory()->create(['name' => '박지훈', 'contact' => '01023456789', 'email' => 'owner@naver.com']);

        $this->actingAs($this->admin, 'admin')
            ->json('patch', "/api/admin/owners/{$owner->id}", ['name' => '박지훈2', 'contact' => '01099998888', 'email' => 'other@naver.com'])
            ->assertStatus(200)
            ->assertJsonPath('data.name', '박지훈2');

        $owner->refresh();
        $this->assertEquals(['박지훈2', '01023456789', 'owner@naver.com'], [$owner->name, $owner->contact, $owner->email]);

        $this->json('patch', "/api/admin/owners/{$owner->id}", [])->assertStatus(422);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_대표를_여럿_탈퇴_처리할_수_있다()
    {
        $withdrawnOwners = Owner::factory()->count(2)->create();
        $keptOwner = Owner::factory()->create();
        $sameIdUser = User::query()->findOrFail($withdrawnOwners->first()->id);
        Center::factory()->create(['owner_id' => $withdrawnOwners->first()->id, 'code' => 'KS482']);
        $withdrawnOwners->first()->update(['password' => 'Strong1234!']);

        $this->actingAs($this->admin, 'admin')
            ->json('delete', '/api/admin/owners', ['ids' => $withdrawnOwners->pluck('id')->all()])
            ->assertStatus(200);

        $withdrawnOwners->each(fn (Owner $owner) => $this->assertSoftDeleted($owner));
        $this->assertNotSoftDeleted($keptOwner);
        $this->assertNotSoftDeleted($sameIdUser);

        $this->logout()
            ->json('post', '/api/owner/sign-in', ['code' => 'KS482', 'password' => 'Strong1234!'])
            ->assertStatus(403)
            ->assertJsonPath('message', '헬스장 코드 또는 비밀번호가 맞지 않습니다.');
    }
}
