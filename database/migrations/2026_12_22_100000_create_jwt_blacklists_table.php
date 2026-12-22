<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 로그아웃, 갱신한 JWT 의 블랙리스트. 지금까지는 캐시(file)에 있어 PHP 서버 밖에서는 읽을 수 없었다. 서버를 Spring 으로 옮기는 동안
// 두 서버가 같은 블랙리스트를 보도록 DB 에 둔다 (App\Services\JwtBlacklistStorage)
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('jwt_blacklists', function (Blueprint $table) {
            // 토큰의 jti 클레임
            $table->string('jti', 64)->primary();
            // 이 시각(초 단위 타임스탬프)이 지나면 무효. null 이면 영원히 무효 (만료가 없는 토큰)
            $table->unsignedBigInteger('valid_until')->nullable();
            // 이 시각이 지나면 행을 지운다 (토큰이 어차피 만료되어 더 볼 일이 없다). null 이면 지우지 않는다
            $table->timestamp('expires_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('jwt_blacklists');
    }
};
