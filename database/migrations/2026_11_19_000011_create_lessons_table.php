<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('lessons', function (Blueprint $table) {
            $table->id();
            $table->foreignId('center_id')->constrained('centers');
            $table->foreignId('center_user_id')->constrained('center_users');
            $table->foreignId('trainer_id')->constrained('trainers');
            $table->foreignId('pt_ticket_id')->constrained('pt_tickets');
            // 이 수업을 만든 예약 신청. pt_bookings 표는 07 PT 예약이 만들어 외래 키는 07 pt_bookings 마이그레이션이 건다
            $table->foreignId('pt_booking_id')->nullable();
            /*
             * 회차. 수업을 만들 때 그 이용권의 횟수를 쓴 수업 수(CANCELED 가 아닌 수업과 늦은 취소 수업) + 1.
             * 횟수를 쓴 수업이 횟수를 돌려받으면(회원의 제때 취소, 관리자 취소) 그보다 큰 회차를 1씩 당기고, 관리자가 취소를 되돌린 수업은 마지막 회차 뒤에 붙인다
             */
            $table->unsignedInteger('round');
            $table->dateTime('scheduled_started_at');
            $table->dateTime('scheduled_ended_at');
            $table->dateTime('started_at')->nullable();
            $table->dateTime('ended_at')->nullable();
            $table->string('status');
            // 회원이 승인된 예약을 수업 시작 24시간 안에 취소한 수업. CANCELED 여도 이용권 횟수를 쓴 것으로 센다. 관리자 수업 수정에서 지우면 불이익이 없어진다 (07 승인 뒤 취소, 정해야할것 07-17)
            $table->boolean('is_late_canceled')->default(false);
            $table->text('memo')->nullable();
            $table->timestamps();

            $table->index(['trainer_id', 'scheduled_started_at']);
            $table->index(['center_user_id', 'scheduled_started_at']);
            $table->index(['center_id', 'scheduled_started_at']);
            // 수업 30분 전 알림
            $table->index(['status', 'scheduled_started_at']);
            // 08 수업일지 미작성 알림 (끝난 지 24 ~ 48시간인 완료 수업)
            $table->index(['status', 'ended_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lessons');
    }
};
