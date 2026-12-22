<?php

namespace App\Http\Middleware;

use App\Utils\Constants;
use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Http\Request;

/*
 * 가드 하나의 토큰으로만 통과시키는 역할 API 묶음 미들웨어 (회원 api, 트레이너 trainer, 대표 owner, 관리자 admin). 하위 클래스는 가드 이름($guard)을 정하고, 계정은 있어도 더 받지 않을 토큰이 있으면 isRevokedToken 을 정한다 (정지된 회원과 트레이너, 비밀번호를 바꾼 대표).
 * 그 가드의 계정이 아니면 다른 가드의 토큰이어도 401 이다. 같은 비밀키로 만든 토큰이어도 토큰에 모델이 적혀 있어(lock_subject) id 가 같은 다른 계정으로 읽히지 않는다.
 * 통과한 요청은 auth() 가 그 가드를 가리킨다.
 *
 * AuthenticatesRequests 를 붙여 Kernel 의 미들웨어 순서(middlewarePriority)에서 auth 미들웨어와 같은 자리에 놓인다.
 * 그래서 모델 바인딩(SubstituteBindings)보다 먼저 돌아 로그인하지 않은 사람이 없는 id(404)와 있는 id(401)를 구분하지 못하고, 앱은 401 에 로그인을 푼다
 */
abstract class GuardMiddleware implements AuthenticatesRequests
{
    // 이 미들웨어가 받는 가드 (config/auth.php)
    protected string $guard;

    public function handle(Request $request, Closure $next)
    {
        $account = auth($this->guard)->user();

        if (!$account || $this->isRevokedToken($account)) {
            return response()->json([
                'message' => Constants::UNAUTHORIZED_MESSAGE,
                'status_code' => 401,
            ], 401);
        }

        auth()->shouldUse($this->guard);

        return $next($request);
    }

    // 계정은 있지만 이 토큰을 더 받지 않는지. 하위 클래스가 정한다 (회원, 트레이너는 이용이 정지된 계정, 대표는 비밀번호를 바꾸기 전에 발급한 토큰)
    protected function isRevokedToken(Authenticatable $account): bool
    {
        return false;
    }
}
