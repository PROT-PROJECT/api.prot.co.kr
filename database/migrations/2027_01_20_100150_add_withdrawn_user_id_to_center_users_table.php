<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 회원이 지점 제공 동의를 철회하면 명부 행의 연결(user_id)을 끊고 원래 계정을 여기에 남긴다.
        // 그 계정이 다시 동의할 때만 이 행을 이어 쓰고, 다른 계정은 새 명부를 받는다
        Schema::table('center_users', function (Blueprint $table) {
            $table->unsignedBigInteger('withdrawn_user_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('center_users', function (Blueprint $table) {
            $table->dropColumn('withdrawn_user_id');
        });
    }
};
