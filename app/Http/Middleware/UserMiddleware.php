<?php

namespace App\Http\Middleware;

use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;

/*
 * 회원 토큰(기본 가드 api)으로만 통과시킨다. 통과한 요청은 auth() 가 회원을 가리킨다 (auth()->user() 가 User).
 * 회원 토큰이 아니면 트레이너, 대표, 관리자 토큰이어도 401 이다
 */
class UserMiddleware extends GuardMiddleware
{
    protected string $guard = 'api';

    /** @param User $account */
    protected function isRevokedToken(Authenticatable $account): bool
    {
        // 관리자가 이용을 정지하면 쓰던 토큰도 끊는다. 앱은 401 에 로그인 화면으로 가고, 다시 로그인하면 정지 안내를 받는다 (SuspendsAccount)
        return $account->isSuspended();
    }
}
