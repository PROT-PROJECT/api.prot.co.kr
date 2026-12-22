<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Sanctum 3 부터 토큰을 만들 때 만료 시각도 저장한다. 이 표는 그 전 버전 모양이라 칸이 없어 Sanctum 토큰을 만들 수 없었다 (지금은 Sanctum 토큰을 만드는 곳이 없다)
return new class extends Migration {
    public function up(): void
    {
        Schema::table('personal_access_tokens', function (Blueprint $table) {
            $table->dateTime('expires_at')->nullable()->after('last_used_at');
        });
    }

    public function down(): void
    {
        Schema::table('personal_access_tokens', function (Blueprint $table) {
            $table->dropColumn('expires_at');
        });
    }
};
