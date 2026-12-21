<?php

namespace Tests\Feature;

use App\Models\ClientError;
use App\Models\Owner;
use App\Models\Trainer;
use App\Utils\AuthUtils;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Tests\BaseTestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

class AuthUtilsTest extends BaseTestCase
{
    private Trainer $trainer;

    private Owner $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->trainer = Trainer::factory()->create();
        $this->owner = Owner::factory()->create();
        $this->assertEquals([$this->user->id, $this->user->id, $this->user->id], [$this->trainer->id, $this->owner->id, $this->admin->id]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 요청_토큰의_계정은_가드를_가리지_않고_찾는다()
    {
        Route::get('/api/test-auth-utils/account', function () {
            $account = AuthUtils::getAccount();

            return response()->json(['type' => $account?->getMorphClass(), 'id' => $account?->getKey()]);
        });

        foreach ([$this->user, $this->trainer, $this->owner, $this->admin] as $account) {
            $this->forgetLogin()
                ->json('get', '/api/test-auth-utils/account', [], ['Authorization' => 'Bearer ' . JWTAuth::fromUser($account)])
                ->assertStatus(200)
                ->assertJson(['type' => $account->getMorphClass(), 'id' => $account->id]);
        }

        $this->forgetLogin()
            ->json('get', '/api/test-auth-utils/account')
            ->assertStatus(200)
            ->assertJson(['type' => null, 'id' => null]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 요청_횟수_제한은_계정_종류와_id로_센다()
    {
        $keys = collect([$this->user, $this->trainer, $this->owner, $this->admin])->map(function ($account) {
            $this->actingAs($account);

            return RateLimiter::limiter('api')(request())->key;
        });

        $this->assertEquals(['user:1', 'trainer:1', 'owner:1', 'admin:1'], $keys->all());

        $this->logout();
        $this->assertEquals(request()->ip(), RateLimiter::limiter('api')(request())->key);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 화면_오류는_보낸_계정을_남긴다()
    {
        foreach ([$this->user, $this->trainer, $this->owner, $this->admin] as $account) {
            $this->forgetLogin()
                ->json('post', '/api/client-errors', ['url' => '/test', 'message' => $account->getMorphClass()], ['Authorization' => 'Bearer ' . JWTAuth::fromUser($account)])
                ->assertStatus(200);

            $clientError = ClientError::query()->where('message', $account->getMorphClass())->sole();
            $this->assertEquals([$account->getMorphClass(), $account->id], [$clientError->account_type, $clientError->account_id]);
            $this->assertTrue($clientError->account->is($account));
        }

        $this->forgetLogin()->json('post', '/api/client-errors', ['url' => '/test', 'message' => 'guest'])->assertStatus(200);

        $this->assertEquals([null, null], [ClientError::query()->where('message', 'guest')->sole()->account_type, ClientError::query()->where('message', 'guest')->sole()->account_id]);
    }
}
