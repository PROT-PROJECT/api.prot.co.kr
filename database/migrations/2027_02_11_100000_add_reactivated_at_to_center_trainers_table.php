<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 퇴사에서 되돌린 때. 트레이너 이름은 계정 전체에 쓰여, 한 번 퇴사한 소속에서는 대표가 바꾸지 못하게 한다
        Schema::table('center_trainers', function (Blueprint $table) {
            $table->dateTime('reactivated_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('center_trainers', function (Blueprint $table) {
            $table->dropColumn('reactivated_at');
        });
    }
};
