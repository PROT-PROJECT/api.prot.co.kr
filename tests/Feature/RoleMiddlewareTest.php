<?php

namespace Tests\Feature;

use App\Models\Owner;
use App\Models\Trainer;
use App\Models\User;
use App\Utils\Constants;
use Illuminate\Support\Facades\Route;
use Tests\BaseTestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/*
 * 역할 미들웨어 user, trainer, owner (00 구조.md 사용자와 로그인). 로그인하지 않았으면 401.
 * 역할마다 계정 표와 가드가 따로다 (회원 users api, 트레이너 trainers trainer, 대표 owners owner).
 * 각 미들웨어는 그 가드의 토큰만 통과시키고 다른 역할, 관리자 토큰은 로그인하지 않은 것과 같은 401 이다.
 * 역할 API 는 각 묶음이 만들어 여기서는 테스트 전용 경로에 미들웨어만 건다
 */
class RoleMiddlewareTest extends BaseTestCase
{
    const ROLES = ['user', 'trainer', 'owner'];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (self::ROLES as $role) {
            Route::middleware($role)->get("/api/test-role/{$role}", fn () => response()->json(['message' => 'ok']));
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 로그인하지_않으면_역할_미들웨어가_401을_돌려준다()
    {
        $this->logout();

        foreach (self::ROLES as $role) {
            $this->json('get', "/api/test-role/{$role}")
                ->assertStatus(401)
                ->assertJson(['message' => Constants::UNAUTHORIZED_MESSAGE]);
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 역할이_다르면_역할_미들웨어가_401을_돌려준다()
    {
        // 회원과 대표도 표와 가드가 달라 서로의 묶음에서 401 이다. 앱이 401 에 로그인을 풀고 로그인 화면으로 보낸다
        $accounts = [
            'user' => User::factory()->create(),
            'owner' => Owner::factory()->create(),
        ];

        foreach ($accounts as $accountRole => $account) {
            $this->actingAs($account);

            foreach (['user', 'owner'] as $role) {
                if ($role === $accountRole) {
                    continue;
                }

                $this->json('get', "/api/test-role/{$role}")
                    ->assertStatus(401)
                    ->assertJson(['message' => Constants::UNAUTHORIZED_MESSAGE]);
            }
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너_토큰이_아니면_트레이너_미들웨어가_401을_돌려준다()
    {
        // 회원, 대표 토큰은 trainer 가드에서 통하지 않는다. 앱이 401 에 로그인을 풀고 로그인 화면으로 보낸다
        foreach ([User::factory()->create(), Owner::factory()->create(), $this->admin] as $account) {
            $this->actingAs($account)
                ->json('get', '/api/test-role/trainer')
                ->assertStatus(401)
                ->assertJson(['message' => Constants::UNAUTHORIZED_MESSAGE]);
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너_토큰은_회원과_대표_미들웨어가_401을_돌려준다()
    {
        // id 가 같은 회원이 있어도 트레이너 토큰으로는 그 회원의 API 에 들어가지 않는다 (lock_subject)
        $trainer = Trainer::factory()->create();
        $this->assertEquals($this->user->id, $trainer->id);
        $headers = ['Authorization' => 'Bearer ' . JWTAuth::fromUser($trainer)];

        foreach (['user', 'owner'] as $role) {
            $this->forgetLogin()
                ->json('get', "/api/test-role/{$role}", [], $headers)
                ->assertStatus(401)
                ->assertJson(['message' => Constants::UNAUTHORIZED_MESSAGE]);
        }

        // 테스트의 로그인(actingAs)으로 trainer 가드에 둔 트레이너도 같다
        $this->actingAs($trainer);

        foreach (['user', 'owner'] as $role) {
            $this->json('get', "/api/test-role/{$role}")->assertStatus(401);
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표_토큰은_회원과_트레이너_미들웨어가_401을_돌려준다()
    {
        // id 가 같은 회원, 트레이너가 있어도 대표 토큰으로는 그 계정의 API 에 들어가지 않는다 (lock_subject)
        $owner = Owner::factory()->create();
        $trainer = Trainer::factory()->create();
        $this->assertEquals([$this->user->id, $this->user->id], [$owner->id, $trainer->id]);
        $headers = ['Authorization' => 'Bearer ' . JWTAuth::fromUser($owner)];

        foreach (['user', 'trainer'] as $role) {
            $this->forgetLogin()
                ->json('get', "/api/test-role/{$role}", [], $headers)
                ->assertStatus(401)
                ->assertJson(['message' => Constants::UNAUTHORIZED_MESSAGE]);
        }

        // 같은 id 의 회원, 트레이너, 관리자 토큰도 대표 미들웨어에서 401 이다
        foreach ([$this->user, $trainer, $this->admin] as $account) {
            $this->forgetLogin()
                ->json('get', '/api/test-role/owner', [], ['Authorization' => 'Bearer ' . JWTAuth::fromUser($account)])
                ->assertStatus(401)
                ->assertJson(['message' => Constants::UNAUTHORIZED_MESSAGE]);
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자_토큰은_역할_미들웨어가_401을_돌려준다()
    {
        // id 가 같은 회원이 있어도 관리자 토큰으로는 그 회원의 API 에 들어가지 않는다 (lock_subject)
        $this->assertEquals($this->user->id, $this->admin->id);
        $headers = ['Authorization' => 'Bearer ' . JWTAuth::fromUser($this->admin)];

        foreach (self::ROLES as $role) {
            $this->forgetLogin()
                ->json('get', "/api/test-role/{$role}", [], $headers)
                ->assertStatus(401)
                ->assertJson(['message' => Constants::UNAUTHORIZED_MESSAGE]);
        }

        // 테스트의 로그인(actingAs)으로 admin 가드에 둔 관리자도 같다
        $this->actingAs($this->admin, 'admin');

        foreach (self::ROLES as $role) {
            $this->json('get', "/api/test-role/{$role}")->assertStatus(401);
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 역할이_맞으면_역할_미들웨어를_통과한다()
    {
        $accounts = [
            'user' => User::factory()->create(),
            'trainer' => Trainer::factory()->create(),
            'owner' => Owner::factory()->create(),
        ];

        foreach ($accounts as $role => $account) {
            $this->actingAs($account)
                ->json('get', "/api/test-role/{$role}")
                ->assertStatus(200)
                ->assertJson(['message' => 'ok']);
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너_미들웨어를_지나면_auth_가_트레이너를_가리킨다()
    {
        Route::middleware('trainer')->get('/api/test-role/trainer-me', fn () => response()->json([
            'class' => get_class(auth()->user()),
            'id' => auth()->id(),
        ]));

        $trainer = Trainer::factory()->create();
        $this->assertEquals($this->user->id, $trainer->id);

        $this->forgetLogin()
            ->json('get', '/api/test-role/trainer-me', [], ['Authorization' => 'Bearer ' . JWTAuth::fromUser($trainer)])
            ->assertStatus(200)
            ->assertJson(['class' => Trainer::class, 'id' => $trainer->id]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표_미들웨어를_지나면_auth_가_대표를_가리킨다()
    {
        Route::middleware('owner')->get('/api/test-role/owner-me', fn () => response()->json([
            'class' => get_class(auth()->user()),
            'id' => auth()->id(),
        ]));

        $owner = Owner::factory()->create();
        $this->assertEquals($this->user->id, $owner->id);

        $this->forgetLogin()
            ->json('get', '/api/test-role/owner-me', [], ['Authorization' => 'Bearer ' . JWTAuth::fromUser($owner)])
            ->assertStatus(200)
            ->assertJson(['class' => Owner::class, 'id' => $owner->id]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 로그인하지_않으면_없는_id_의_경로도_404_가_아니라_401_이다()
    {
        // 모델 바인딩(SubstituteBindings)보다 로그인 확인이 먼저 돌아야 로그인하지 않은 사람이 id 가 있는지 알 수 없고, 앱이 401 에 로그인을 푼다
        $this->logout();

        $uris = [
            '/api/trainer/routines/999999',
            '/api/admin/centers/999999',
            '/api/workouts/999999',
            '/api/owner/payments/999999',
        ];

        foreach ($uris as $uri) {
            $this->forgetLogin()->json('get', $uri)->assertStatus(401);
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 다른_계정_토큰이면_없는_id_의_경로도_404_가_아니라_401_이다()
    {
        // 역할마다 가드가 따로라 그 가드의 토큰이 아니면 모델 바인딩 전에 401 이다
        $owner = Owner::factory()->create();
        $trainer = Trainer::factory()->create();

        $uris = [
            '/api/trainer/routines/999999' => $this->user,
            '/api/admin/centers/999999' => $trainer,
            '/api/workouts/999999' => $owner,
            '/api/owner/payments/999999' => $this->user,
        ];

        foreach ($uris as $uri => $account) {
            $this->forgetLogin()
                ->json('get', $uri, [], ['Authorization' => 'Bearer ' . JWTAuth::fromUser($account)])
                ->assertStatus(401);
        }
    }
}
