<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 관리자 2단계 인증 (인증 앱). 비밀키는 APP_KEY 로 암호화해 두고, confirmed_at 이 있어야 로그인에 코드를 묻는다
        Schema::table('admins', function (Blueprint $table) {
            $table->text('totp_secret')->nullable();
            $table->dateTime('totp_confirmed_at')->nullable();
            $table->unsignedBigInteger('totp_last_step')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('admins', function (Blueprint $table) {
            $table->dropColumn(['totp_secret', 'totp_confirmed_at', 'totp_last_step']);
        });
    }
};
