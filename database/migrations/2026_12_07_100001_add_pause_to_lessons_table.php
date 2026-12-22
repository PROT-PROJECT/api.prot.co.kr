<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * 트레이너앱 수업 진행 중의 [일시정지] (정해야할것 확정된 것 08-D). 회원 운동 일시정지(workouts)와 같은 방식이다.
 * 멈춘 동안은 paused_at 을 채우고, 다시 시작하면 멈춘 시간을 paused_seconds 에 더한다. 수업 시간은 멈춘 시간을 뺀다
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('lessons', function (Blueprint $table) {
            $table->dateTime('paused_at')->nullable()->after('confirmed_at');
            $table->unsignedInteger('paused_seconds')->default(0)->after('paused_at');
        });
    }

    public function down(): void
    {
        Schema::table('lessons', function (Blueprint $table) {
            $table->dropColumn(['paused_at', 'paused_seconds']);
        });
    }
};
