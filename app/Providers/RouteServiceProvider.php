<?php

namespace App\Providers;

use App\Utils\AuthUtils;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

class RouteServiceProvider extends ServiceProvider
{
    public const HOME = '/home';

    public const AUTH_REQUESTS_PER_MINUTE = 20;

    public const VERIFY_REQUESTS_PER_MINUTE = 30;

    public const CLIENT_ERROR_REQUESTS_PER_MINUTE = 30;

    public const UPLOAD_REQUESTS_PER_MINUTE = 30;

    public const VIEW_REQUESTS_PER_MINUTE = 30;

    public const LINK_PREVIEW_REQUESTS_PER_MINUTE = 30;

    public const INSTALL_CLICK_REQUESTS_PER_MINUTE = 300;

    public const APP_INSTALL_REQUESTS_PER_MINUTE = 10;

    public function boot()
    {
        $this->configureRateLimiting();

        $this->routes(function () {
            Route::prefix('api')
                ->middleware('api')
                ->namespace($this->namespace)
                ->group(base_path('routes/api.php'));

            Route::middleware('web')
                ->namespace($this->namespace)
                ->group(base_path('routes/web.php'));
        });
    }

    protected function configureRateLimiting()
    {
        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(500)->by($this->getAccountKey($request));
        });

        RateLimiter::for('auth', function (Request $request) {
            return $this->limitByIp($request, self::AUTH_REQUESTS_PER_MINUTE);
        });

        RateLimiter::for('verify', function (Request $request) {
            return $this->limitByIp($request, self::VERIFY_REQUESTS_PER_MINUTE);
        });

        RateLimiter::for('client-error', function (Request $request) {
            return $this->limitByIp($request, self::CLIENT_ERROR_REQUESTS_PER_MINUTE);
        });

        RateLimiter::for('upload', function (Request $request) {
            return $this->limitByIp($request, self::UPLOAD_REQUESTS_PER_MINUTE);
        });

        RateLimiter::for('view', function (Request $request) {
            return Limit::perMinute(self::VIEW_REQUESTS_PER_MINUTE)->by($request->ip());
        });

        RateLimiter::for('link-preview', function (Request $request) {
            return Limit::perMinute(self::LINK_PREVIEW_REQUESTS_PER_MINUTE)->by($this->getAccountKey($request));
        });

        RateLimiter::for('install-click', function (Request $request) {
            return $this->limitByIp($request, self::INSTALL_CLICK_REQUESTS_PER_MINUTE);
        });

        RateLimiter::for('app-install', function (Request $request) {
            return $this->limitByIp($request, self::APP_INSTALL_REQUESTS_PER_MINUTE);
        });
    }

    private function getAccountKey(Request $request): string
    {
        $account = AuthUtils::getAccount();

        return $account ? $account->getMorphClass() . ':' . $account->getKey() : $request->ip();
    }

    private function limitByIp(Request $request, int $requestsPerMinute)
    {
        return Limit::perMinute($requestsPerMinute)
            ->by($request->ip())
            ->response(function (Request $request, array $headers) {
                return response()->json([
                    'message' => '요청이 너무 많습니다. 잠시 후 다시 시도해주세요.',
                    'status_code' => 403,
                ], 403, $headers);
            });
    }
}
