<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * 대표가 비밀번호를 바꾼 시각 (정해야할것 01-M). 비밀번호 찾기로 바꾸면 채운다 (Owner\AuthController::resetPassword).
 * 이 시각보다 먼저 발급한 대표 토큰은 다른 기기 것이어도 대표 API 가 401 로 막는다 (OwnerMiddleware). 바꾼 적이 없으면 비어 있다
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('owners', function (Blueprint $table) {
            $table->dateTime('password_changed_at')->nullable()->after('password');
        });
    }

    public function down(): void
    {
        Schema::table('owners', function (Blueprint $table) {
            $table->dropColumn('password_changed_at');
        });
    }
};
