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

    public const ADMIN_PASSWORD_CODE_REQUESTS_PER_MINUTE = 5;

    public const ADMIN_PASSWORD_RESET_REQUESTS_PER_MINUTE = 10;

    // 가입 코드 확인·등록: 계정마다, 접속 주소마다 1분 한도
    public const JOIN_CODE_REQUESTS_PER_MINUTE = 20;

    public const JOIN_CODE_IP_REQUESTS_PER_MINUTE = 60;

    // 채팅 메시지 도배 방지. 계정마다 MESSAGE_WINDOW_SECONDS 초에 MESSAGES_PER_WINDOW 개까지 보낸다
    public const MESSAGES_PER_WINDOW = 10;

    public const MESSAGE_WINDOW_SECONDS = 10;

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

        RateLimiter::for('admin-password-code', function (Request $request) {
            return $this->limitByIp($request, self::ADMIN_PASSWORD_CODE_REQUESTS_PER_MINUTE);
        });

        RateLimiter::for('admin-password-reset', function (Request $request) {
            return $this->limitByIp($request, self::ADMIN_PASSWORD_RESET_REQUESTS_PER_MINUTE);
        });

        RateLimiter::for('join-code', function (Request $request) {
            return [
                $this->limitByIp($request, self::JOIN_CODE_REQUESTS_PER_MINUTE)->by('account:' . $this->getAccountKey($request)),
                $this->limitByIp($request, self::JOIN_CODE_IP_REQUESTS_PER_MINUTE),
            ];
        });

        // 화면이 안내 문구를 띄우도록 IP 한도와 같이 403 과 message 로 거절한다
        RateLimiter::for('message', function (Request $request) {
            return Limit::perSecond(self::MESSAGES_PER_WINDOW, self::MESSAGE_WINDOW_SECONDS)
                ->by($this->getAccountKey($request))
                ->response(function (Request $request, array $headers) {
                    return response()->json([
                        'message' => '메시지를 너무 빠르게 보내고 있어요. 잠시 후 다시 시도해주세요.',
                        'status_code' => 403,
                    ], 403, $headers);
                });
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
