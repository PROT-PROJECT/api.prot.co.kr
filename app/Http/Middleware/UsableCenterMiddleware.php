<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/*
 * 이용요금을 결제하지 않아 지금 이용할 수 없는 지점(Center::isUsable)에서 대표 API 를 막는다 (고객 답 12-14, 설계서 17 이용요금.md).
 * 대표 묶음 전체에 걸고, 대표 웹이 요금 결제 화면을 그리는 데 쓰는 API(내 정보, 지점 목록과 고르기, 지점 추가, 지금 센터 조회, 이용요금, 로그아웃)만 뺀다 (routes/api.php).
 * 지금 센터가 없거나 내 지점이 아니면 그대로 보내서 각 API 가 '선택한 헬스장이 없습니다.' 로 거절한다
 */
class UsableCenterMiddleware
{
    const PAYMENT_REQUIRED_MESSAGE = '이용요금을 결제한 뒤 이용하실 수 있습니다.';

    public function handle(Request $request, Closure $next)
    {
        if (auth()->user()->getCurrentCenter()?->isUsable() === false) {
            return response()->json([
                'message' => self::PAYMENT_REQUIRED_MESSAGE,
                'status_code' => 403,
            ], 403);
        }

        return $next($request);
    }
}
