<?php

namespace App\Http\Middleware;

use App\Utils\Constants;
use Closure;
use Illuminate\Http\Request;

class AdminRoleMiddleware
{
    public function handle(Request $request, Closure $next, string ...$roles)
    {
        if (!auth()->user()->hasRole(...$roles)) {
            return response()->json([
                'message' => Constants::FORBIDDEN_MESSAGE,
                'status_code' => 403,
            ], 403);
        }

        return $next($request);
    }
}
