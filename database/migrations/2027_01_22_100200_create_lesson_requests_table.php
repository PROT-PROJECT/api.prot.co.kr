<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 대표 승인이 있어야 바뀌는 요청. 회원의 예약 변경·취소, 마감한 수업의 트레이너 회차 복구 (새 서버가 쓴다)
        Schema::create('lesson_requests', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('center_id');
            // RESCHEDULE, CANCEL, RESTORE
            $table->string('type', 20);
            $table->unsignedBigInteger('lesson_id')->index();
            $table->unsignedBigInteger('pt_booking_id')->nullable()->index();
            $table->unsignedBigInteger('center_user_id');
            $table->unsignedBigInteger('trainer_id');
            $table->string('reason', 200)->nullable();
            $table->dateTime('requested_started_at')->nullable();
            // 취소 요청의 차감 여부는 요청한 때로 정한다. 대표의 답이 늦어도 바뀌지 않는다
            $table->boolean('is_late')->default(false);
            // PENDING, APPROVED, REJECTED
            $table->string('status', 20)->default('PENDING');
            $table->string('reject_reason', 200)->nullable();
            $table->dateTime('decided_at')->nullable();
            $table->timestamps();
            $table->index(['center_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lesson_requests');
    }
};
