<?php

namespace App\Http\Middleware;

use App\Enums\ClientPlatform;
use App\Models\CenterAppUsage;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;

class RecordAppUsage
{
    public function handle(Request $request, Closure $next)
    {
        $response = $next($request);

        $user = auth()->user();

        if ($user === null) {
            return $response;
        }

        $platform = ClientPlatform::fromRequest($request);
        $centerId = $user->getCurrentCenterId();

        if ($centerId && $platform !== null) {
            CenterAppUsage::record($user, $centerId, $platform);
        }

        return $response;
    }
}
