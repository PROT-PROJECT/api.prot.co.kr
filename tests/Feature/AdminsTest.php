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
use App\Models\AdminActivityLog;
use App\Enums\AdminRole;
use Tests\BaseTestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/*
 * 관리자 로그인(이메일과 비밀번호)과 내 정보 (01 가입과 로그인).
 * 관리자는 회원(users), 트레이너(trainers), 대표(owners)와 다른 테이블(admins), 다른 가드(admin)로 로그인한다.
 * 네 가드는 같은 JWT 비밀키로 토큰을 만들어서, 토큰에 든 모델 표시(config/jwt.php 의 lock_subject)로만 서로를 구분한다.
 * 그래서 같은 id 의 다른 계정과 관리자를 두고, 한쪽 토큰이 다른 쪽으로 통하지 않는지 실제 토큰으로 확인한다
 */
class AdminsTest extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // 대표 팩토리 이메일(safeEmail)과 겹치지 않게 정한 값을 쓴다
        $this->admin->update(['email' => 'admin@test.com']);

        // 로그인 흐름 검증이라 비로그인 상태에서 시작한다 (팩토리 계정의 비밀번호는 1234)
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

        // actingAs 가 아니라 실제 토큰 해석 경로를 타게 한다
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

        // 401 이어야 프론트가 관리자 로그인만 풀고 관리자 로그인 화면으로 보낸다
        $this->json('get', '/api/admin/admins/me', [], ['Authorization' => "Bearer {$token}"])->assertStatus(401);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자_로그인은_관리자_계정만_받는다()
    {
        // 대표도 이메일과 비밀번호가 있지만 owners 의 계정이라 관리자 로그인(admins)에서 찾지 않는다. 막지 않으면 대표가 관리자 토큰을 받는다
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
        // 토큰의 id 만 보고 통과시키면 같은 id 의 관리자로 들어가진다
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
            // 같은 id 의 관리자를 두어 id 가 아니라 토큰의 모델로 막는지 본다 (트레이너 1번은 setUp 의 관리자 1번과 id 가 같다)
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

        // 회원 묶음(user)은 회원 토큰(api 가드)만, 트레이너 묶음(trainer)은 트레이너 토큰(trainer 가드)만, 대표 묶음(owner)은 대표 토큰(owner 가드)만 받는다
        $this->forgetLogin()->json('get', '/api/users/me', [], $headers)->assertStatus(401)->assertJsonMissingPath('data');
        $this->forgetLogin()->json('get', '/api/check-ins', [], $headers)->assertStatus(401)->assertJsonMissingPath('data');
        $this->forgetLogin()->json('get', '/api/trainer/trainers/me', [], $headers)->assertStatus(401)->assertJsonMissingPath('data');
        $this->forgetLogin()->json('get', '/api/owner/owners/me', [], $headers)->assertStatus(401)->assertJsonMissingPath('data');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자_요청_뒤에_로그아웃하면_회원_토큰으로_회원_API를_쓸_수_있다()
    {
        // 테스트 보조 함수 확인. 관리자 요청은 기본 가드를 admin 으로 바꾼다 (AdminMiddleware 의 shouldUse('admin'))
        $adminToken = $this->adminLogin($this->admin->email, '1234')->assertStatus(200)->json('data.token');
        $this->forgetLogin()
            ->json('get', '/api/admin/admins/me', [], ['Authorization' => "Bearer {$adminToken}"])
            ->assertStatus(200);
        $this->assertEquals('admin', config('auth.defaults.guard'));

        // logout() 이 기본 가드를 api 로 되돌리지 않으면 다음 요청에서 가드를 적지 않은 auth() 가 회원 토큰을 admin 가드로 읽는다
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

        // IP 당 요청 한도(RouteServiceProvider 의 auth 한도)도 403 이라 문구로 계정 잠금인지 가린다
        $this->adminLogin($this->admin->email, '1234')
            ->assertStatus(403)
            ->assertJsonPath('message', '로그인 시도 횟수를 초과했습니다. 5분 후 다시 시도해주세요.')
            ->assertJsonMissingPath('data.token');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 실패_횟수는_입력한_이메일_글자가_아니라_계정으로_센다()
    {
        $this->failLogins('/api/admin/login', $this->admin->email, LoginThrottle::MAX_ATTEMPTS);

        // 운영 DB(MySQL utf8mb4_unicode_ci)는 대소문자나 ā, ａ 같은 글자가 달라도 같은 계정을 찾아 로그인시키지만 테스트 DB(SQLite)는 찾지 못한다.
        // 그래서 같은 계정의 이메일을 바꿔 두고, 입력한 글자가 달라도 같은 계정이면 실패를 이어서 세는지 본다
        $this->admin->update(['email' => 'renamed@test.com']);

        $this->adminLogin('renamed@test.com', '1234')
            ->assertStatus(403)
            ->assertJsonPath('message', '로그인 시도 횟수를 초과했습니다. 5분 후 다시 시도해주세요.');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 없는_계정은_이메일의_대소문자를_바꿔도_같은_실패로_센다()
    {
        // 없는 계정은 입력한 이메일을 소문자로 맞춰 센다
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

        // 횟수가 지워지지 않았다면 여기서 누적 5회를 넘겨 잠긴다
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
        // 실패 횟수는 가드와 계정 id 로 센다. 가드를 빼면 id 가 같은 대표의 실패로 관리자가 잠긴다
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
        // 휴대폰으로 로그인하는 회원, 트레이너 계정은 비밀번호 칸이 없다. 이메일과 비밀번호가 있는 계정은 관리자(admins)와 대표(owners)뿐이다
        foreach (['users', 'trainers'] as $table) {
            $this->assertFalse(Schema::hasColumn($table, 'password'), $table);
            $this->assertFalse(Schema::hasColumn($table, 'email'), $table);
        }

        $this->adminLogin('nopassword@test.com', '1234')
            ->assertStatus(422)
            ->assertJsonPath('message', '이메일 또는 비밀번호를 잘못 입력했습니다.')
            ->assertJsonMissingPath('data.token');

        // 공백은 빈 값으로 바뀌어 비밀번호 칸 검증에서 거절된다
        $this->adminLogin('nopassword@test.com', ' ')
            ->assertStatus(422)
            ->assertJsonPath('message', '비밀번호를 입력해주세요.')
            ->assertJsonMissingPath('data.token');

        $this->assertGuest('admin');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 같은_IP는_1분에_정해진_횟수까지만_로그인을_요청할_수_있다()
    {
        // 계정 잠금과 구분하려고 매번 다른 없는 이메일로 요청한다 (없는 계정은 입력한 이메일마다 따로 센다)
        for ($i = 0; $i < RouteServiceProvider::AUTH_REQUESTS_PER_MINUTE; $i++) {
            $this->adminLogin("nobody{$i}@test.com", 'wrong-password')->assertStatus(422);
        }

        $this->adminLogin($this->admin->email, '1234')
            ->assertStatus(403)
            ->assertJson(['message' => '요청이 너무 많습니다. 잠시 후 다시 시도해주세요.']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 로그인과_계정_권한_변경을_기록한다()
    {
        $this->adminLogin($this->admin->email, '1234')->assertStatus(200);
        $this->actingAs($this->admin, 'admin');
        $target = Admin::factory()->create(['role' => AdminRole::GENERAL]);
        $this->json('patch', "/api/admin/admins/{$target->id}", ['name' => '변경', 'role' => AdminRole::SUPER])->assertStatus(200);
        $this->json('delete', '/api/admin/admins', ['ids' => [$target->id]])->assertStatus(200);

        $this->assertEquals(
            [
                [AdminActivityLog::SIGN_IN, null, null, null],
                [AdminActivityLog::ROLE_CHANGED, $target->id, AdminRole::GENERAL, AdminRole::SUPER],
                [AdminActivityLog::ADMIN_DELETED, $target->id, AdminRole::SUPER, null],
            ],
            AdminActivityLog::query()->orderBy('id')->get()->map(fn (AdminActivityLog $log) => [$log->action, $log->target_admin_id, $log->old_role, $log->new_role])->all(),
        );
    }
}
