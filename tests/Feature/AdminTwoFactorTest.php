<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Utils\Totp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AdminTwoFactorTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'Admin!2345';

    public function test_표준_예시_값과_같다(): void
    {
        // RFC 6238 부록 B (비밀키 "12345678901234567890"), 6자리
        $secret = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';
        $this->assertSame('287082', Totp::code($secret, intdiv(59, 30)));
        $this->assertSame('081804', Totp::code($secret, intdiv(1111111109, 30)));
        $this->assertSame('005924', Totp::code($secret, intdiv(1234567890, 30)));
    }

    public function test_등록한_관리자만_로그인에_코드가_필요하다(): void
    {
        $this->freezeTime();
        $admin = Admin::factory()->create(['password' => self::PASSWORD]);
        $login = ['email' => $admin->email, 'password' => self::PASSWORD];
        $this->postJson('/api/admin/login', $login)->assertOk()->assertJsonStructure(['data' => ['token']]);

        $this->actingAs($admin, 'admin');
        $this->postJson('/api/admin/two-factor', ['password' => 'wrong'])->assertStatus(422);
        $secret = $this->postJson('/api/admin/two-factor', ['password' => self::PASSWORD])->assertOk()->json('data.secret');
        $this->assertNotSame($secret, $admin->fresh()->getRawOriginal('totp_secret'));
        // 확인 전에는 비밀번호만으로 로그인한다
        $this->postJson('/api/admin/login', $login)->assertOk()->assertJsonStructure(['data' => ['token']]);

        $step = intdiv(now()->getTimestamp(), 30);
        $this->actingAs($admin->fresh(), 'admin');
        $this->postJson('/api/admin/two-factor/confirm', ['code' => Totp::code($secret, $step - 1)])->assertOk();
        $this->actingAs($admin->fresh(), 'admin');
        $this->getJson('/api/admin/two-factor')->assertJsonPath('data.enabled', true);
        $this->postJson('/api/admin/two-factor', ['password' => self::PASSWORD])->assertForbidden();

        $this->postJson('/api/admin/login', $login)->assertOk()
            ->assertJsonPath('data.two_factor_required', true)->assertJsonMissingPath('data.token');
        // 등록에 쓴 코드는 다시 못 쓴다
        $this->postJson('/api/admin/login', $login + ['code' => Totp::code($secret, $step - 1)])->assertStatus(422);
        $this->postJson('/api/admin/login', $login + ['code' => Totp::code($secret, $step)])->assertOk()->assertJsonStructure(['data' => ['token']]);
        $this->postJson('/api/admin/login', $login + ['code' => Totp::code($secret, $step)])->assertStatus(422);
    }

    public function test_확인하는_사이에_다시_시작하면_켜지지_않는다(): void
    {
        $this->freezeTime();
        $secret = Totp::secret();
        $admin = Admin::factory()->create(['password' => self::PASSWORD]);
        $admin->forceFill(['totp_secret' => $secret])->save();
        // 코드를 받아들인 직후에 다른 창에서 비밀키가 바뀐다
        $isReplaced = false;
        DB::listen(function ($query) use ($admin, &$isReplaced) {
            if (!$isReplaced && str_starts_with($query->sql, 'update') && str_contains($query->sql, 'totp_last_step')) {
                $isReplaced = true;
                DB::table('admins')->where('id', $admin->id)->update(['totp_secret' => Crypt::encryptString(Totp::secret())]);
            }
        });

        $this->actingAs($admin, 'admin');
        $this->postJson('/api/admin/two-factor/confirm', ['code' => Totp::code($secret, intdiv(now()->getTimestamp(), 30))])->assertForbidden();
        $this->assertTrue($isReplaced);
        $this->assertFalse($admin->fresh()->hasTwoFactor());
    }

    public function test_코드는_여러_번_틀리면_잠기고_명령으로_해제한다(): void
    {
        $this->freezeTime();
        $secret = Totp::secret();
        $admin = Admin::factory()->create(['password' => self::PASSWORD]);
        $admin->forceFill(['totp_secret' => $secret, 'totp_confirmed_at' => now()])->save();
        $login = ['email' => $admin->email, 'password' => self::PASSWORD];
        $step = intdiv(now()->getTimestamp(), 30);
        $valid = [Totp::code($secret, $step - 1), Totp::code($secret, $step), Totp::code($secret, $step + 1)];
        $wrong = collect(['000000', '111111', '222222', '333333'])->first(fn ($code) => !in_array($code, $valid, true));

        // IP 를 바꾸고 비밀번호만 보내도 횟수는 이어진다
        for ($i = 0; $i < Admin::TOTP_MAX_ATTEMPTS; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => "10.0.0.$i"]);
            $this->postJson('/api/admin/login', $login)->assertOk();
            $this->postJson('/api/admin/login', $login + ['code' => $wrong])->assertStatus(422);
        }
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.1.1']);
        $this->postJson('/api/admin/login', $login + ['code' => $valid[1]])->assertForbidden();

        $this->artisan('admin:totp-reset', ['email' => $admin->email])->assertSuccessful();
        $this->postJson('/api/admin/login', $login)->assertOk()->assertJsonStructure(['data' => ['token']]);
        $this->artisan('admin:totp-reset', ['email' => 'none@example.com'])->assertFailed();
    }
}
