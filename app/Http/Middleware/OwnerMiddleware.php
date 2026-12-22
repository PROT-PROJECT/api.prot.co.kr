<?php

namespace App\Http\Middleware;

use App\Models\Owner;
use Illuminate\Contracts\Auth\Authenticatable;

/*
 * 대표 토큰(owner 가드)으로만 통과시킨다. 통과한 요청은 auth() 가 대표를 가리킨다 (auth()->user() 가 Owner).
 * 대표 토큰이 아니면 회원, 트레이너, 관리자 토큰이어도 401 이다.
 * 비밀번호를 바꾸기 전에 발급한 대표 토큰도 401 이다. 비밀번호 찾기로 바꾸면 다른 기기의 로그인이 끊긴다 (정해야할것 01-M)
 */
class OwnerMiddleware extends GuardMiddleware
{
    protected string $guard = 'owner';

    /** @param Owner $account */
    protected function isRevokedToken(Authenticatable $account): bool
    {
        // 요청의 토큰으로 대표를 찾았으면 늘 토큰이 있다. 토큰 없이 로그인한 상태(테스트의 actingAs)는 볼 발급 시각이 없다
        if (!auth($this->guard)->getToken()) {
            return false;
        }

        return $account->isTokenIssuedBeforePasswordChange((int) auth($this->guard)->getPayload()->get('iat'));
    }
}
