<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 탈퇴 회원의 출석을 분리 보관할 때 남기는 마지막 방문일 한 값. 휴면 판정이 분리 때문에 바뀌지 않게 하고, 보관 기간이 지나면 지운다
        Schema::table('center_users', function (Blueprint $table) {
            $table->date('last_visited_on')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('center_users', function (Blueprint $table) {
            $table->dropColumn('last_visited_on');
        });
    }
};
