<?php

namespace App\Http\Middleware;

use App\Models\Trainer;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Carbon;

/*
 * 트레이너 토큰(trainer 가드)으로만 통과시킨다. 통과한 요청은 auth() 가 트레이너를 가리킨다 (auth()->user() 가 Trainer).
 * 트레이너 토큰이 아니면 회원, 대표, 관리자 토큰이어도 401 이다.
 * 트레이너를 users 에서 분리하기 전에 받은 트레이너 토큰도 회원 모델 토큰이라 401 이 되어 트레이너앱이 다시 로그인하게 된다
 */
class TrainerMiddleware extends GuardMiddleware
{
    protected string $guard = 'trainer';

    /** @param Trainer $account */
    protected function isRevokedToken(Authenticatable $account): bool
    {
        // 관리자가 이용을 정지하면 쓰던 토큰도 끊는다. 앱은 401 에 로그인 화면으로 가고, 다시 로그인하면 정지 안내를 받는다 (SuspendsAccount)
        // 탈퇴한 뒤 복구해도 탈퇴 전에 다른 기기에 발급한 토큰은 되살리지 않는다
        return $account->isSuspended()
            || ($account->restored_at !== null && (int) auth($this->guard)->getPayload()->get('iat') < Carbon::parse($account->restored_at)->timestamp);
    }
}
