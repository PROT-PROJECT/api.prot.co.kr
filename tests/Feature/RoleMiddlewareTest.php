<?php

namespace Tests\Feature;

use App\Models\Owner;
use App\Models\Trainer;
use App\Models\User;
use App\Utils\Constants;
use Illuminate\Support\Facades\Route;
use Tests\BaseTestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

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
        $trainer = Trainer::factory()->create();
        $this->assertEquals($this->user->id, $trainer->id);
        $headers = ['Authorization' => 'Bearer ' . JWTAuth::fromUser($trainer)];

        foreach (['user', 'owner'] as $role) {
            $this->forgetLogin()
                ->json('get', "/api/test-role/{$role}", [], $headers)
                ->assertStatus(401)
                ->assertJson(['message' => Constants::UNAUTHORIZED_MESSAGE]);
        }

        $this->actingAs($trainer);

        foreach (['user', 'owner'] as $role) {
            $this->json('get', "/api/test-role/{$role}")->assertStatus(401);
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표_토큰은_회원과_트레이너_미들웨어가_401을_돌려준다()
    {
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
        $this->assertEquals($this->user->id, $this->admin->id);
        $headers = ['Authorization' => 'Bearer ' . JWTAuth::fromUser($this->admin)];

        foreach (self::ROLES as $role) {
            $this->forgetLogin()
                ->json('get', "/api/test-role/{$role}", [], $headers)
                ->assertStatus(401)
                ->assertJson(['message' => Constants::UNAUTHORIZED_MESSAGE]);
        }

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
