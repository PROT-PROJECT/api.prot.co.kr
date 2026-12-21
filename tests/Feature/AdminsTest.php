<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Center;
use App\Models\Owner;
use App\Models\Trainer;
use App\Models\User;
use App\Providers\RouteServiceProvider;
use App\Utils\Constants;
use App\Utils\LoginThrottle;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\BaseTestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

class AdminsTest extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->admin->update(['email' => 'admin@test.com']);

        $this->logout();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 로그인으로_받은_토큰으로_내_정보를_조회할_수_있다()
    {
        $token = $this->adminLogin($this->admin->email, '1234')
            ->assertStatus(200)
            ->assertJsonPath('data.admin.id', $this->admin->id)
            ->assertJsonPath('data.admin.name', $this->admin->name)
            ->assertJsonMissingPath('data.admin.password')
            ->json('data.token');

        $this->forgetLogin();

        $this->json('get', '/api/admin/admins/me', [], ['Authorization' => "Bearer {$token}"])
            ->assertStatus(200)
            ->assertJsonPath('data.id', $this->admin->id)
            ->assertJsonPath('data.email', $this->admin->email);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 토큰_없이는_관리자_내_정보를_조회할_수_없다()
    {
        $this->json('get', '/api/admin/admins/me')
            ->assertStatus(401)
            ->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자_토큰은_30일_동안_쓸_수_있다()
    {
        $token = $this->adminLogin($this->admin->email, '1234')->assertStatus(200)->json('data.token');

        $this->assertEquals(30 * 24 * 60, $this->getTokenTtlMinutes($token));

        $this->travel(30 * 24 * 60 - 1)->minutes();
        $this->forgetLogin();

        $this->json('get', '/api/admin/admins/me', [], ['Authorization' => "Bearer {$token}"])->assertStatus(200);

        $this->travel(2)->minutes();
        $this->forgetLogin();

        $this->json('get', '/api/admin/admins/me', [], ['Authorization' => "Bearer {$token}"])->assertStatus(401);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자_로그인은_관리자_계정만_받는다()
    {
        Owner::factory()->create(['email' => 'owner@test.com']);

        $this->adminLogin('owner@test.com', '1234')
            ->assertStatus(422)
            ->assertJsonPath('message', '이메일 또는 비밀번호를 잘못 입력했습니다.')
            ->assertJsonMissingPath('data.token');

        $this->assertGuest('admin');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원_토큰으로는_관리자_API를_쓸_수_없다()
    {
        $this->assertEquals($this->user->id, $this->admin->id);

        $this->verifyContact($this->user->contact);
        $token = $this->json('post', '/api/sign-in', ['contact' => $this->user->contact])
            ->assertStatus(200)
            ->assertJsonPath('data.result', 'signed_in')
            ->json('data.token');
        $this->forgetLogin();

        $this->json('get', '/api/admin/admins/me', [], ['Authorization' => "Bearer {$token}"])
            ->assertStatus(401)
            ->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE)
            ->assertJsonMissingPath('data');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너와_대표_토큰으로도_관리자_API를_쓸_수_없다()
    {
        foreach ([Trainer::factory()->create(), Owner::factory()->create()] as $account) {
            if (!Admin::query()->whereKey($account->id)->exists()) {
                Admin::factory()->create(['id' => $account->id]);
            }
            $headers = ['Authorization' => 'Bearer ' . JWTAuth::fromUser($account)];

            $this->forgetLogin()
                ->json('get', '/api/admin/users', [], $headers)
                ->assertStatus(401)
                ->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE);
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자_토큰으로는_회원_API를_쓸_수_없다()
    {
        $this->assertEquals($this->user->id, $this->admin->id);

        $token = $this->adminLogin($this->admin->email, '1234')->assertStatus(200)->json('data.token');
        $headers = ['Authorization' => "Bearer {$token}"];

        $this->forgetLogin()->json('get', '/api/users/me', [], $headers)->assertStatus(401)->assertJsonMissingPath('data');
        $this->forgetLogin()->json('get', '/api/check-ins', [], $headers)->assertStatus(401)->assertJsonMissingPath('data');
        $this->forgetLogin()->json('get', '/api/trainer/trainers/me', [], $headers)->assertStatus(401)->assertJsonMissingPath('data');
        $this->forgetLogin()->json('get', '/api/owner/owners/me', [], $headers)->assertStatus(401)->assertJsonMissingPath('data');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자_요청_뒤에_로그아웃하면_회원_토큰으로_회원_API를_쓸_수_있다()
    {
        $adminToken = $this->adminLogin($this->admin->email, '1234')->assertStatus(200)->json('data.token');
        $this->forgetLogin()
            ->json('get', '/api/admin/admins/me', [], ['Authorization' => "Bearer {$adminToken}"])
            ->assertStatus(200);
        $this->assertEquals('admin', config('auth.defaults.guard'));

        $this->logout();
        $this->assertEquals('api', config('auth.defaults.guard'));

        $userHeaders = ['Authorization' => 'Bearer ' . JWTAuth::fromUser($this->user)];

        $this->json('patch', '/api/users/me', ['nickname' => '지훈'], $userHeaders)
            ->assertStatus(200)
            ->assertJsonPath('data.id', $this->user->id)
            ->assertJsonPath('data.nickname', '지훈');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 비밀번호를_5회_틀리면_맞는_비밀번호도_거절된다()
    {
        $this->failLogins('/api/admin/login', $this->admin->email, LoginThrottle::MAX_ATTEMPTS);

        $this->adminLogin($this->admin->email, '1234')
            ->assertStatus(403)
            ->assertJsonPath('message', '로그인 시도 횟수를 초과했습니다. 5분 후 다시 시도해주세요.')
            ->assertJsonMissingPath('data.token');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 실패_횟수는_입력한_이메일_글자가_아니라_계정으로_센다()
    {
        $this->failLogins('/api/admin/login', $this->admin->email, LoginThrottle::MAX_ATTEMPTS);

        $this->admin->update(['email' => 'renamed@test.com']);

        $this->adminLogin('renamed@test.com', '1234')
            ->assertStatus(403)
            ->assertJsonPath('message', '로그인 시도 횟수를 초과했습니다. 5분 후 다시 시도해주세요.');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 없는_계정은_이메일의_대소문자를_바꿔도_같은_실패로_센다()
    {
        $this->failLogins('/api/admin/login', 'nobody@test.com', LoginThrottle::MAX_ATTEMPTS);

        $this->adminLogin(Str::upper('nobody@test.com'), '1234')
            ->assertStatus(403)
            ->assertJsonPath('message', '로그인 시도 횟수를 초과했습니다. 5분 후 다시 시도해주세요.');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 로그인에_성공하면_실패_횟수가_지워진다()
    {
        $this->failLogins('/api/admin/login', $this->admin->email, LoginThrottle::MAX_ATTEMPTS - 1);

        $this->adminLogin($this->admin->email, '1234')->assertStatus(200);

        $this->failLogins('/api/admin/login', $this->admin->email, LoginThrottle::MAX_ATTEMPTS - 1);

        $this->adminLogin($this->admin->email, '1234')->assertStatus(200);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 잠금_시간이_지나면_다시_로그인할_수_있다()
    {
        $this->failLogins('/api/admin/login', $this->admin->email, LoginThrottle::MAX_ATTEMPTS);

        $this->travel(LoginThrottle::DECAY_SECONDS + 1)->seconds();

        $this->adminLogin($this->admin->email, '1234')->assertStatus(200);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 한_계정이_잠겨도_다른_계정은_로그인할_수_있다()
    {
        $otherAdmin = Admin::factory()->create(['email' => 'other-admin@test.com']);

        $this->failLogins('/api/admin/login', $this->admin->email, LoginThrottle::MAX_ATTEMPTS);

        $this->adminLogin($otherAdmin->email, '1234')->assertStatus(200);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표_로그인이_잠겨도_id_가_같은_관리자는_로그인할_수_있다()
    {
        $owner = Owner::factory()->create(['email' => 'owner@test.com', 'password' => '1234']);
        Center::factory()->create(['owner_id' => $owner->id, 'code' => 'KS482']);
        $this->assertEquals($owner->id, $this->admin->id);

        for ($i = 0; $i < LoginThrottle::MAX_ATTEMPTS; $i++) {
            $this->json('post', '/api/owner/sign-in', ['code' => 'KS482', 'password' => 'wrong-password'])->assertStatus(403);
        }
        $this->json('post', '/api/owner/sign-in', ['code' => 'KS482', 'password' => '1234'])
            ->assertStatus(403)
            ->assertJsonPath('message', '로그인 시도 횟수를 초과했습니다. 5분 후 다시 시도해주세요.');

        $this->adminLogin($this->admin->email, '1234')->assertStatus(200);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 비밀번호가_없는_계정은_어떤_비밀번호로도_로그인할_수_없다()
    {
        foreach (['users', 'trainers'] as $table) {
            $this->assertFalse(Schema::hasColumn($table, 'password'), $table);
            $this->assertFalse(Schema::hasColumn($table, 'email'), $table);
        }

        $this->adminLogin('nopassword@test.com', '1234')
            ->assertStatus(422)
            ->assertJsonPath('message', '이메일 또는 비밀번호를 잘못 입력했습니다.')
            ->assertJsonMissingPath('data.token');

        $this->adminLogin('nopassword@test.com', ' ')
            ->assertStatus(422)
            ->assertJsonPath('message', '비밀번호를 입력해주세요.')
            ->assertJsonMissingPath('data.token');

        $this->assertGuest('admin');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 같은_IP는_1분에_정해진_횟수까지만_로그인을_요청할_수_있다()
    {
        for ($i = 0; $i < RouteServiceProvider::AUTH_REQUESTS_PER_MINUTE; $i++) {
            $this->adminLogin("nobody{$i}@test.com", 'wrong-password')->assertStatus(422);
        }

        $this->adminLogin($this->admin->email, '1234')
            ->assertStatus(403)
            ->assertJson(['message' => '요청이 너무 많습니다. 잠시 후 다시 시도해주세요.']);
    }
}
