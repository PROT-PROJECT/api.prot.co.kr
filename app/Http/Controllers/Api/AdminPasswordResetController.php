<?php

namespace App\Http\Controllers\Api;

use Illuminate\Support\Facades\DB;
use App\Models\AdminActivityLog;
use App\Http\Requests\AdminPasswordResetRequest;
use App\Mail\VerificationCode;
use App\Models\Admin;
use App\Utils\Mail;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

// 관리자 비밀번호 찾기. 관리자는 휴대폰이 없어 메일 인증번호로 한다. 계정이 있는지는 응답으로 알려주지 않는다
class AdminPasswordResetController extends ApiController
{
    const CODE_MINUTES = 10;

    const MAX_PER_HOUR = 5;

    const WRONG_CODE_MESSAGE = '인증번호가 맞지 않거나 만료됐습니다.';

    const TOO_MANY_MESSAGE = '요청이 많습니다. 1시간 뒤 다시 시도해주세요.';

    public function store(AdminPasswordResetRequest $request)
    {
        $email = strtolower($request->email);
        $admin = Admin::query()->where('email', $email)->first();
        $subject = $this->subject($admin, $email);

        // 재설정과 같은 잠금: 처리 중인 재설정이 새로 받은 인증번호를 지우지 않는다
        return $this->locked($subject, function () use ($admin, $subject) {
            if (!RateLimiter::attempt("admin-password-code:{$subject}", self::MAX_PER_HOUR, fn () => true, 3600)) {
                return $this->failed(self::TOO_MANY_MESSAGE);
            }

            if ($admin) {
                $code = (string) random_int(100000, 999999);
                Cache::put($this->cacheKey($admin), Hash::make($code), now()->addMinutes(self::CODE_MINUTES));
                // 응답 시간으로 계정이 있는지 드러나지 않게 응답 뒤에 보낸다
                dispatch(fn () => Mail::to($admin->email)->send(new VerificationCode($code)))->afterResponse();
            }

            return $this->success();
        });
    }

    public function update(AdminPasswordResetRequest $request)
    {
        $email = strtolower($request->email);
        $admin = Admin::query()->where('email', $email)->first();
        $subject = $this->subject($admin, $email);

        return $this->locked($subject, fn () => $this->reset($request, $admin, $subject));
    }

    // 같은 계정의 요청은 순서대로 처리한다
    private function locked(string $subject, \Closure $callback)
    {
        return Cache::lock("admin-password-reset-lock:{$subject}", 10)->block(5, $callback);
    }

    private function reset(AdminPasswordResetRequest $request, ?Admin $admin, string $subject)
    {
        // 틀린 횟수는 인증번호를 새로 받아도 이어서 센다
        $failKey = "admin-password-fail:{$subject}";

        if (RateLimiter::tooManyAttempts($failKey, self::MAX_PER_HOUR)) {
            return $this->failed(self::TOO_MANY_MESSAGE);
        }

        $hash = $admin ? Cache::get($this->cacheKey($admin)) : null;

        if ($hash === null || !Hash::check($request->code, $hash)) {
            RateLimiter::hit($failKey, 3600);

            return $this->failed(self::WRONG_CODE_MESSAGE);
        }

        Cache::forget($this->cacheKey($admin));
        RateLimiter::clear($failKey);
        DB::transaction(function () use ($admin, $request) {
            $admin->update(['password' => $request->password, 'password_changed_at' => now()]);
            AdminActivityLog::record(AdminActivityLog::PASSWORD_CHANGED, $admin->id, $admin->id);
        });

        return $this->success();
    }

    // 횟수는 계정으로 센다 (LoginThrottle::key 와 같은 규칙). 없는 계정은 입력한 값으로 센다
    private function subject(?Admin $admin, string $email): string
    {
        return $admin ? "id:{$admin->id}" : "input:{$email}";
    }

    private function cacheKey(Admin $admin): string
    {
        return "admin-password-reset:{$admin->id}";
    }
}
