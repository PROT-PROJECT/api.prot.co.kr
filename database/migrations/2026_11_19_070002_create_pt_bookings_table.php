<?php

use App\Enums\PtBookingStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        /*
         * PT 예약 신청. 행을 지우지 않고 상태로 남긴다 (관리자 삭제만 지운다).
         * 같은 시간 겹침은 unique 로 막지 않는다. 반려, 취소한 행이 같은 시각에 남고 길이(lesson_minutes)가 달라서,
         * 신청과 수락 때 트레이너 trainers 행을 lockForUpdate 로 잡고 확인한다
         */
        Schema::create('pt_bookings', function (Blueprint $table) {
            $table->id();
            // 신청한 센터. 회원이 헬스장을 바꿔도 바뀌지 않는다
            $table->foreignId('center_id')->constrained('centers');
            $table->foreignId('center_user_id')->constrained('center_users');
            $table->foreignId('trainer_id')->constrained('trainers');
            // 고른 상품 (트레이너 등록 상품, PT 결제 묶음)
            $table->foreignId('pt_product_id')->nullable()->constrained('pt_products');
            // 쓰는 이용권. 다회권 보유 묶음은 신청 때, 상품을 고른 신청은 수락 때 채운다
            $table->foreignId('pt_ticket_id')->nullable()->constrained('pt_tickets');
            // 신청 때의 상품명 또는 이용권 이름과 1회 시간
            $table->string('product_name', 50);
            $table->unsignedInteger('lesson_minutes');
            $table->dateTime('scheduled_started_at');
            $table->dateTime('scheduled_ended_at');
            // 운동 목적 PtPurpose 값 배열
            $table->json('purposes')->nullable();
            // 요청 사항 (최대 200자)
            $table->text('description')->nullable();
            $table->string('status')->default(PtBookingStatus::PENDING);
            // 트레이너가 수락하거나 반려한 시각
            $table->dateTime('responded_at')->nullable();
            // 회원이 취소한 시각
            $table->dateTime('canceled_at')->nullable();
            // 회원이 예약 시간을 바꾼 시각. 신청마다 한 번만 바꿀 수 있어 값이 있으면 더 바꾸지 못한다 (07 예약 변경)
            $table->dateTime('rescheduled_at')->nullable();
            $table->timestamps();

            $table->index(['trainer_id', 'status', 'scheduled_started_at']);
            $table->index(['center_id', 'trainer_id', 'status']);
            $table->index(['center_user_id', 'created_at']);
            $table->index(['pt_ticket_id', 'status']);
        });

        // 수업을 만든 예약 신청. lessons 표가 pt_bookings 보다 먼저 만들어져 외래 키를 여기서 건다 (SQLite 테스트 DB 는 만든 뒤의 외래 키를 걸지 않는다)
        Schema::table('lessons', function (Blueprint $table) {
            $table->foreign('pt_booking_id')->references('id')->on('pt_bookings');
        });
    }

    public function down(): void
    {
        Schema::table('lessons', function (Blueprint $table) {
            $table->dropForeign(['pt_booking_id']);
        });

        Schema::dropIfExists('pt_bookings');
    }
};
