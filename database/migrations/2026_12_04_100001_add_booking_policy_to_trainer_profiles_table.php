<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * 트레이너앱 마이의 예약 변경·취소 설정 (Figma 수정본 997:20540 "확정된 수업에 적용할 예약 정책을 정해요.").
 * 트레이너가 승인해 확정된 수업을 회원이 바꾸거나 취소할 수 있는지다. 처음에는 둘 다 허용이다 (지금까지와 같은 동작).
 * 승인 전 대기 신청은 이 설정과 상관없이 회원이 바꾸고 취소한다
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('trainer_profiles', function (Blueprint $table) {
            $table->boolean('allows_booking_reschedule')->default(true)->after('one_line_introduction');
            $table->boolean('allows_booking_cancel')->default(true)->after('allows_booking_reschedule');
        });
    }

    public function down(): void
    {
        Schema::table('trainer_profiles', function (Blueprint $table) {
            $table->dropColumn(['allows_booking_reschedule', 'allows_booking_cancel']);
        });
    }
};
