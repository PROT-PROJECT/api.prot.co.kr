<?php

namespace Tests\Feature;

use App\Models\PushToken;
use App\Models\Trainer;
use App\Models\User;
use Tests\BaseTestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/*
 * 15 알림: 기기 토큰 등록과 지우기 (회원, 트레이너). 앱을 열 때, 로그인 직후, 토큰이 새로 올 때 등록하고 로그아웃 직전에 지운다.
 * 한 기기는 마지막으로 로그인한 계정 하나에만 붙는다 (정해야할것 15-F8). 역할 거부는 NotificationsTest 에 같이 둔다
 */
class PushTokensTest extends BaseTestCase
{
    const TOKEN = 'cJ3kX9vQ2mR7tY1wZ5aB8d:APA91bHq0Xk2Lm9Np3Rs7Tu1Vw5Yz8Ab4Cd6Ef0Gh2Ij4Kl6Mn8Op0Qr2St4Uv6Wx8Yz0';

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_기기_토큰을_등록할_수_있다()
    {
        $this->json('post', '/api/push-tokens', ['token' => self::TOKEN])->assertStatus(200);

        $pushToken = PushToken::query()->where('token', self::TOKEN)->sole();
        $this->assertEquals([$this->user->getMorphClass(), $this->user->id], [$pushToken->account_type, $pushToken->account_id]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_같은_기기_토큰을_다시_등록해도_한_행만_남는다()
    {
        $this->freezeSecond();
        $this->json('post', '/api/push-tokens', ['token' => self::TOKEN])->assertStatus(200);
        $firstUpdatedAt = PushToken::query()->sole()->updated_at;

        $this->travel(1)->minutes();
        $this->json('post', '/api/push-tokens', ['token' => self::TOKEN])->assertStatus(200);

        $pushToken = PushToken::query()->sole();
        $this->assertEquals(now()->format('Y-m-d H:i:s'), $pushToken->updated_at->format('Y-m-d H:i:s'));
        $this->assertTrue($pushToken->updated_at->gt($firstUpdatedAt));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_다른_계정이_쓰던_기기_토큰을_등록하면_자기_것으로_옮겨진다()
    {
        // 한 기기에서 계정을 바꿔 로그인하면 앞 계정 푸시가 그 기기로 오지 않는다. 두 계정이 동시에 보내도 token unique 와 upsert 라 행은 하나다
        PushToken::factory()->for($this->other, 'account')->create(['token' => self::TOKEN]);

        $this->json('post', '/api/push-tokens', ['token' => self::TOKEN])->assertStatus(200);

        $this->assertTrue(PushToken::query()->sole()->account->is($this->user));

        // 같은 기기로 트레이너앱에 로그인한 트레이너가 같은 토큰을 보내면 트레이너 것으로 옮겨진다 (id 가 같아도 계정 종류로 나뉜다)
        $trainer = Trainer::factory()->create();
        $this->assertEquals($this->user->id, $trainer->id);

        $this->actingAs($trainer)->json('post', '/api/trainer/push-tokens', ['token' => self::TOKEN])->assertStatus(200);

        $this->assertTrue(PushToken::query()->sole()->account->is($trainer));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_글자가_아닌_토큰을_보낼_수_없다()
    {
        // 숫자 0 이 통과하면 MySQL 이 숫자로 시작하지 않는 모든 토큰을 0 과 같다고 봐서 지우기에서 남의 토큰이 잡힌다
        foreach ([0, ['token']] as $token) {
            $this->json('post', '/api/push-tokens', ['token' => $token])->assertStatus(422)->assertJsonValidationErrors('token');
            $this->json('delete', '/api/push-tokens', ['token' => $token])->assertStatus(422)->assertJsonValidationErrors('token');
        }

        $this->json('post', '/api/push-tokens', ['token' => str_repeat('a', 256)])->assertStatus(422)->assertJsonValidationErrors('token');
        $this->assertEquals(0, PushToken::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_기기_토큰을_지울_수_있다()
    {
        $pushToken = PushToken::factory()->for($this->user, 'account')->create(['token' => self::TOKEN]);
        $otherDevice = PushToken::factory()->for($this->user, 'account')->create();

        $this->json('delete', '/api/push-tokens', ['token' => self::TOKEN])->assertStatus(200);

        $this->assertModelMissing($pushToken);
        $this->assertModelExists($otherDevice);

        // 없는 토큰이면 지울 것 없이 성공이다
        $this->json('delete', '/api/push-tokens', ['token' => self::TOKEN])->assertStatus(200);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_다른_사람의_기기_토큰을_지울_수_없다()
    {
        $othersToken = PushToken::factory()->for($this->other, 'account')->create(['token' => self::TOKEN]);

        $this->json('delete', '/api/push-tokens', ['token' => self::TOKEN])->assertStatus(200);

        $this->assertModelExists($othersToken);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_탈퇴하면_기기_토큰이_지워진다()
    {
        $myToken = PushToken::factory()->for($this->user, 'account')->create();
        $othersToken = PushToken::factory()->for($this->other, 'account')->create();

        // 관리자 탈퇴 처리와 회원 탈퇴가 같이 부르는 User::withdraw
        $this->actingAs($this->admin, 'admin')
            ->json('delete', '/api/admin/users', ['ids' => [$this->user->id]])
            ->assertStatus(200);

        $this->assertModelMissing($myToken);
        $this->assertModelExists($othersToken);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_탈퇴_API로_탈퇴해도_기기_토큰이_지워진다()
    {
        // DELETE /api/users 도 관리자 탈퇴 처리와 같은 User::withdraw 를 불러 계정이 지워질 때(deleted) 토큰을 지운다 (16 마이와 탈퇴)
        $myToken = PushToken::factory()->for($this->user, 'account')->create();
        $othersToken = PushToken::factory()->for($this->other, 'account')->create();

        // 탈퇴는 요청에 쓴 로그인 토큰을 무효화해서(auth()->logout()) actingAs 대신 토큰을 실어 보낸다
        $headers = ['Authorization' => 'Bearer ' . JWTAuth::fromUser($this->user)];
        $this->forgetLogin()->json('delete', '/api/users', [], $headers)->assertStatus(200);

        $this->assertSoftDeleted($this->user);
        $this->assertModelMissing($myToken);
        $this->assertModelExists($othersToken);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_기기_토큰을_등록할_수_있다()
    {
        $trainer = Trainer::factory()->create();

        $this->actingAs($trainer)->json('post', '/api/trainer/push-tokens', ['token' => self::TOKEN])->assertStatus(200);

        $pushToken = PushToken::query()->where('token', self::TOKEN)->sole();
        $this->assertEquals([$trainer->getMorphClass(), $trainer->id], [$pushToken->account_type, $pushToken->account_id]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_기기_토큰을_지울_수_있다()
    {
        $trainer = Trainer::factory()->create();
        $pushToken = PushToken::factory()->for($trainer, 'account')->create(['token' => self::TOKEN]);

        $this->actingAs($trainer)->json('delete', '/api/trainer/push-tokens', ['token' => self::TOKEN])->assertStatus(200);

        $this->assertModelMissing($pushToken);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_같은_id_회원의_기기_토큰을_지울_수_없다()
    {
        // 회원과 트레이너는 id 가 겹쳐도 다른 계정이라 트레이너 지우기에서 회원 토큰이 잡히지 않는다
        $trainer = Trainer::factory()->create();
        $this->assertEquals($this->user->id, $trainer->id);
        $usersToken = PushToken::factory()->for($this->user, 'account')->create(['token' => self::TOKEN]);

        $this->actingAs($trainer)->json('delete', '/api/trainer/push-tokens', ['token' => self::TOKEN])->assertStatus(200);

        $this->assertModelExists($usersToken);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_탈퇴_처리되면_기기_토큰이_지워진다()
    {
        // 같은 id 의 회원 토큰은 남는다
        $trainer = Trainer::factory()->create();
        $trainerToken = PushToken::factory()->for($trainer, 'account')->create();
        $usersToken = PushToken::factory()->for($this->user, 'account')->create();

        $this->actingAs($this->admin, 'admin')
            ->json('delete', '/api/admin/trainers', ['ids' => [$trainer->id]])
            ->assertStatus(200);

        $this->assertSoftDeleted($trainer);
        $this->assertModelMissing($trainerToken);
        $this->assertModelExists($usersToken);
    }
}
