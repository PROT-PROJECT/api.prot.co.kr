<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;

class BroadcastServiceProvider extends ServiceProvider
{
    /**
     * Bootstrap any application services.
     *
     * @return void
     */
    public function boot()
    {
        // 채널 인증 주소는 가드마다 routes/api.php 에 둔다 (회원 /api, 트레이너 /api/trainer, 대표 /api/owner 의 broadcasting/auth).
        // 기본 Broadcast::routes() 는 세션(web) 로그인 기준이라 쓰지 않는다
        require base_path('routes/channels.php');
    }
}
