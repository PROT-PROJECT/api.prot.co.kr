<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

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
