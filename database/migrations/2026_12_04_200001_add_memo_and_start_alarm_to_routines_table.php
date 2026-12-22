<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Figma 수정본 회원 일지 작성(1:12321)에 루틴 메모(선택)와 반복 / 알림(반복 요일, 시작 알림 시각) 묶음이 생겼다.
 * 반복 요일은 Weekday 값(MON ~ SUN) 목록이고, 시작 알림을 켜면 그 요일 그 시각에 회원에게 루틴 시작 알림을 보낸다 (notifications:routine-reminders)
 * 시작 알림 시각은 다른 요일별 시간(center_hours, availabilities)처럼 HH:MM 글자다
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('routines', function (Blueprint $table) {
            $table->text('memo')->nullable()->after('target_minutes');
            $table->json('repeat_weekdays')->nullable()->after('memo');
            $table->unsignedTinyInteger('is_start_alarm_on')->default(0)->after('repeat_weekdays');
            $table->string('start_alarm_time', 5)->nullable()->after('is_start_alarm_on');
        });
    }

    public function down(): void
    {
        Schema::table('routines', function (Blueprint $table) {
            $table->dropColumn(['memo', 'repeat_weekdays', 'is_start_alarm_on', 'start_alarm_time']);
        });
    }
};
