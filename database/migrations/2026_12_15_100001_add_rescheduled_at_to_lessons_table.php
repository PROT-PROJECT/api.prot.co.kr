<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * 수업 일정을 마지막으로 다시 잡은 시각. 시작 시각을 옮기거나(회원 예약 변경, 관리자 수업 수정) 관리자가 취소, 진행 중, 완료에서 예정으로 되돌린 때다. 비어있으면 처음 잡은 일정 그대로다.
 * 수업 30분 전 알림(notifications:lesson-reminders)이 시작 30분 안에 다시 잡은 수업은 보내지 않고, 알림을 보낸 뒤 다시 잡은 수업은 새로 보내려고 둔다
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('lessons', function (Blueprint $table) {
            $table->dateTime('rescheduled_at')->nullable()->after('scheduled_ended_at');
        });
    }

    public function down(): void
    {
        Schema::table('lessons', function (Blueprint $table) {
            $table->dropColumn('rescheduled_at');
        });
    }
};
