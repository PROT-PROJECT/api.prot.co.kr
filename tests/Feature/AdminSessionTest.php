<?php

namespace Tests\Feature;

use App\Models\Admin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// 관리자 로그인은 12시간만 유지된다
class AdminSessionTest extends TestCase
{
    use RefreshDatabase;

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자_로그인_토큰은_12시간_뒤에_끊긴다()
    {
        Admin::factory()->create(['email' => 'session@naver.com', 'password' => 'Passw0rd!']);
        $token = $this->postJson('/api/admin/login', ['email' => 'session@naver.com', 'password' => 'Passw0rd!'])->assertOk()->json('data.token');
        $payload = json_decode(base64_decode(strtr(explode('.', $token)[1], '-_', '+/')), true);
        $this->assertSame(12 * 3600, $payload['exp'] - $payload['iat']);

        $this->travel(11)->hours();
        $this->getMe($token)->assertOk();
        $this->travel(2)->hours();
        $this->getMe($token)->assertStatus(401);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 만료가_더_긴_관리자_토큰도_발급_12시간_뒤에는_막고_갱신도_못_한다()
    {
        $admin = Admin::factory()->create();
        $token = auth('admin')->setTTL(43200)->login($admin);
        auth('admin')->forgetUser();

        $this->json('post', '/api/renew-token', [], ['Authorization' => "Bearer {$token}"])->assertStatus(401);
        $this->travel(13)->hours();
        $this->getMe($token)->assertStatus(401);
    }

    private function getMe(string $token)
    {
        // 앞 요청에서 찾아 둔 관리자를 지워 토큰을 다시 읽게 한다
        $this->app['auth']->forgetGuards();

        return $this->json('get', '/api/admin/admins/me', [], ['Authorization' => "Bearer {$token}"]);
    }
}
