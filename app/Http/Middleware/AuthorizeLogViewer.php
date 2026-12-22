<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

class AuthorizeLogViewer
{
    public function handle(Request $request, \Closure $next)
    {
        $validKey = config('app.log_viewer_key');
        $providedKey = $request->query('key') ?? $request->cookie('log_viewer_key');

        if ($providedKey !== $validKey) {
            abort(403);
        }

        $response = $next($request);

        // API 요청이 아닌 경우에만 쿠키 설정
        $isApiRequest = str_contains($request->url(), 'log-viewer/api');
        if (!$isApiRequest) {
            return $response->cookie('log_viewer_key', $providedKey, 60 * 24 * 30);
        }

        return $response;
    }
}