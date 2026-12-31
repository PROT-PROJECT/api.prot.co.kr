<?php

namespace Tests\Feature;

use App\Mail\VerificationCode;
use App\Models\Admin;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Sleep;
use Tests\BaseTestCase;

class AdminPasswordResetTest extends BaseTestCase
{
    private function reset(string $code)
    {
        return $this->json('post', '/api/admin/password-reset', ['email' => 'boss@prot.test', 'code' => $code, 'password' => 'Newpass12!', 'password_confirmation' => 'Newpass12!']);
    }

    private function requestCode(): string
    {
        $code = '';
        $this->json('post', '/api/admin/password-reset/code', ['email' => 'boss@prot.test'])->assertStatus(200);
        Mail::assertSent(VerificationCode::class, function (VerificationCode $mail) use (&$code) {
            $code = $mail->code;

            return true;
        });

        return $code;
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 메일_인증번호로_비밀번호를_바꾸면_예전_토큰은_막힌다()
    {
        Mail::fake();
        $admin = Admin::factory()->create(['email' => 'boss@prot.test']);
        $oldToken = auth('admin')->claims(['iat' => now()->subMinute()->timestamp])->login($admin);
        $code = $this->requestCode();

        $this->reset($code === '000000' ? '111111' : '000000')->assertJsonPath('message', '인증번호가 맞지 않거나 만료됐습니다.');
        $this->reset($code)->assertStatus(200);
        $this->assertDatabaseHas('admin_activity_logs', ['action' => 'PASSWORD_CHANGED', 'admin_id' => $admin->id]);
        $this->assertDatabaseCount('admin_activity_logs', 1);

        $this->assertTrue(Hash::check('Newpass12!', $admin->refresh()->password));
        auth('admin')->logout(false);
        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', "Bearer {$oldToken}")->json('get', '/api/admin/admins/me')->assertStatus(401);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 없는_이메일도_같은_응답이고_메일은_보내지_않는다()
    {
        Mail::fake();

        $this->json('post', '/api/admin/password-reset/code', ['email' => 'nobody@prot.test'])->assertStatus(200);

        Mail::assertNothingSent();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 다섯_번_틀리면_맞는_인증번호도_거절한다()
    {
        Mail::fake();
        Admin::factory()->create(['email' => 'boss@prot.test']);
        $code = $this->requestCode();
        $wrong = $code === '000000' ? '111111' : '000000';

        for ($i = 0; $i < 5; $i++) {
            $this->reset($wrong);
        }

        $this->reset($code)->assertJsonPath('message', '요청이 많습니다. 1시간 뒤 다시 시도해주세요.');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 재설정을_처리하는_동안에는_인증번호_발급도_차례를_기다린다()
    {
        Mail::fake();
        $admin = Admin::factory()->create(['email' => 'boss@prot.test']);
        $this->freezeTime();
        Sleep::fake(syncWithCarbon: true);
        Cache::lock("admin-password-reset-lock:id:{$admin->id}", 10)->get();

        $this->json('post', '/api/admin/password-reset/code', ['email' => 'boss@prot.test'])->assertStatus(403)->assertJson(['status_code' => 403]);

        Mail::assertNothingSent();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자_관리에서_비밀번호를_바꿔도_변경_시각을_남긴다()
    {
        $super = Admin::factory()->create(['role' => \App\Enums\AdminRole::SUPER]);
        $admin = Admin::factory()->create();

        $this->actingAs($super, 'admin')->json('patch', "/api/admin/admins/{$admin->id}", ['name' => $admin->name, 'password' => 'Newpass12!', 'password_confirmation' => 'Newpass12!'])->assertStatus(200);

        $this->assertNotNull($admin->refresh()->password_changed_at);
    }

    public function test_ip_limits_are_counted_separately_and_show_a_message(): void
    {
        $blocked = ['message' => '요청이 너무 많습니다. 잠시 후 다시 시도해주세요.', 'status_code' => 403];
        $code = fn () => $this->json('post', '/api/admin/password-reset/code', ['email' => 'nobody@prot.test']);

        $code()->assertStatus(200);
        for ($i = 0; $i < 4; $i++) {
            $this->json('post', '/api/admin/password-reset', ['email' => 'nobody@prot.test', 'code' => '000000', 'password' => 'Newpass12!', 'password_confirmation' => 'Newpass12!']);
        }
        // 재설정 시도는 발급 한도를 쓰지 않는다
        for ($i = 0; $i < 4; $i++) {
            $code()->assertStatus(200);
        }
        $code()->assertStatus(403)->assertJson($blocked);
    }
}
