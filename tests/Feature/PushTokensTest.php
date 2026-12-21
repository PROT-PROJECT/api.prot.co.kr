<?php

namespace Tests\Feature;

use App\Models\PushToken;
use App\Models\Trainer;
use App\Models\User;
use Tests\BaseTestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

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
        PushToken::factory()->for($this->other, 'account')->create(['token' => self::TOKEN]);

        $this->json('post', '/api/push-tokens', ['token' => self::TOKEN])->assertStatus(200);

        $this->assertTrue(PushToken::query()->sole()->account->is($this->user));

        $trainer = Trainer::factory()->create();
        $this->assertEquals($this->user->id, $trainer->id);

        $this->actingAs($trainer)->json('post', '/api/trainer/push-tokens', ['token' => self::TOKEN])->assertStatus(200);

        $this->assertTrue(PushToken::query()->sole()->account->is($trainer));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_글자가_아닌_토큰을_보낼_수_없다()
    {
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

        $this->actingAs($this->admin, 'admin')
            ->json('delete', '/api/admin/users', ['ids' => [$this->user->id]])
            ->assertStatus(200);

        $this->assertModelMissing($myToken);
        $this->assertModelExists($othersToken);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_탈퇴_API로_탈퇴해도_기기_토큰이_지워진다()
    {
        $myToken = PushToken::factory()->for($this->user, 'account')->create();
        $othersToken = PushToken::factory()->for($this->other, 'account')->create();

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
        $trainer = Trainer::factory()->create();
        $this->assertEquals($this->user->id, $trainer->id);
        $usersToken = PushToken::factory()->for($this->user, 'account')->create(['token' => self::TOKEN]);

        $this->actingAs($trainer)->json('delete', '/api/trainer/push-tokens', ['token' => self::TOKEN])->assertStatus(200);

        $this->assertModelExists($usersToken);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_탈퇴_처리되면_기기_토큰이_지워진다()
    {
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
