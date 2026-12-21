<?php

namespace App\Http\Middleware;

use App\Utils\Constants;
use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Http\Request;

abstract class GuardMiddleware implements AuthenticatesRequests
{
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

    protected function isRevokedToken(Authenticatable $account): bool
    {
        return false;
    }
}
