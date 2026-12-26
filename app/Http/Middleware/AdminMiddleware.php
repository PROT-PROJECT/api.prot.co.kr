<?php

namespace App\Http\Middleware;

use App\Models\Admin;
use Illuminate\Contracts\Auth\Authenticatable;

/*
 * 관리자 토큰(admin 가드)으로만 통과시킨다. 통과한 요청은 auth() 가 관리자를 가리킨다 (auth()->user() 가 Admin).
 * 관리자 토큰이 아니면 회원, 트레이너, 대표 토큰이어도 401 이다. 프론트는 401 에만 관리자 로그인을 풀고 로그인 화면으로 보내고, 403 은 알림만 띄운다.
 * 관리자를 users.is_admin 에서 분리하기 전에 받은 관리자 토큰은 회원 모델 토큰이라, 403 으로 두면 알림만 계속 뜨고 다시 로그인하게 되지 않는다
 */
class AdminMiddleware extends GuardMiddleware
{
    protected string $guard = 'admin';

    /** @param Admin $account */
    protected function isRevokedToken(Authenticatable $account): bool
    {
        // 요청의 토큰으로 관리자를 찾았으면 늘 토큰이 있다. 토큰 없이 로그인한 상태(테스트의 actingAs)는 볼 발급 시각이 없다
        if ($account->password_changed_at === null || !auth($this->guard)->getToken()) {
            return false;
        }

        return $account->isTokenIssuedBeforePasswordChange((int) auth($this->guard)->getPayload()->get('iat'));
    }
}
