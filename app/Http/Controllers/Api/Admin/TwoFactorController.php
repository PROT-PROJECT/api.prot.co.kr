<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\ApiController;
use App\Models\Admin;
use App\Utils\Totp;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

// 본인 계정의 2단계 인증 등록. 해제는 서버 명령(admin:totp-reset)으로만 한다
class TwoFactorController extends ApiController
{
    private const ALREADY_MESSAGE = '이미 2단계 인증을 사용 중입니다.';

    private const RESTART_MESSAGE = '등록을 처음부터 다시 해 주세요.';

    public function show()
    {
        return $this->success(['enabled' => auth('admin')->user()->hasTwoFactor()]);
    }

    /** 등록 시작: 비밀번호를 다시 확인하고 새 비밀키를 준다. confirm 전까지는 로그인에 영향이 없다 */
    public function store(Request $request)
    {
        $request->validate(['password' => ['required', 'string', 'max:500']]);

        $admin = auth('admin')->user();
        $key = 'admin-totp-password|' . $admin->id;
        if (RateLimiter::hit($key, 300) > 5) {
            return $this->failed('비밀번호를 여러 번 잘못 입력했습니다. 5분 후 다시 시도해주세요.');
        }
        if (!Hash::check($request->input('password'), $admin->password)) {
            throw ValidationException::withMessages(['password' => ['비밀번호가 맞지 않습니다.']]);
        }
        RateLimiter::clear($key);

        $secret = Totp::secret();
        $isSaved = Admin::query()->whereKey($admin->id)->whereNull('totp_confirmed_at')
            ->toBase()->update(['totp_secret' => Crypt::encryptString($secret), 'totp_last_step' => null]) === 1;
        if (!$isSaved) {
            return $this->failed(self::ALREADY_MESSAGE);
        }

        return $this->success(['secret' => $secret, 'uri' => Totp::uri($secret, $admin->email)]);
    }

    /** 인증 앱에 뜬 코드가 맞으면 켠다 */
    public function confirm(Request $request)
    {
        $request->validate(['code' => ['required', 'string', 'max:10']]);

        $admin = auth('admin')->user();
        if ($admin->hasTwoFactor() || $admin->totp_secret === null) {
            return $this->failed($admin->hasTwoFactor() ? self::ALREADY_MESSAGE : self::RESTART_MESSAGE);
        }
        if (!$admin->consumeTotpCode($request->input('code'))) {
            return $this->failed(Admin::TOTP_LOCKED_MESSAGE);
        }

        // 그 사이 다시 시작해 비밀키가 바뀌었으면 켜지지 않는다
        $isEnabled = Admin::query()->whereKey($admin->id)->where('totp_secret', $admin->getRawOriginal('totp_secret'))
            ->toBase()->update(['totp_confirmed_at' => now()]) === 1;
        if (!$isEnabled) {
            return $this->failed(self::RESTART_MESSAGE);
        }

        return $this->success(['enabled' => true]);
    }
}
