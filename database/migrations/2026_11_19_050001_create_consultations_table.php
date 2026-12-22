<?php

use App\Enums\ConsultationStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        /*
         * 상담 신청. 행을 지우지 않고 상태로 남긴다 (관리자 삭제만 지운다). 상담에는 트레이너와 금액이 없다.
         * 같은 시간 겹침은 unique 로 막지 않는다. 반려된 행이 같은 시각에 남아서, 신청할 때 센터 centers 행을 lockForUpdate 로 잡고 확인한다
         */
        Schema::create('consultations', function (Blueprint $table) {
            $table->id();
            // 신청한 센터. 회원이 헬스장을 바꿔도 바뀌지 않는다
            $table->foreignId('center_id')->constrained('centers');
            $table->foreignId('center_user_id')->constrained('center_users');
            // 방문 목적 ConsultationPurpose
            $table->string('purpose');
            // 방문 일시. 정각에 시작하는 1시간 칸이고 끝 시각은 visited_at + 1시간이다
            $table->dateTime('visited_at');
            // 요청 사항 (최대 200자)
            $table->text('description')->nullable();
            $table->string('status')->default(ConsultationStatus::PENDING);
            // 반려 사유 (최대 200자)
            $table->text('reject_reason')->nullable();
            // 대표가 수락하거나 반려한 시각
            $table->dateTime('answered_at')->nullable();
            $table->timestamps();

            $table->index(['center_id', 'visited_at']);
            $table->index(['center_id', 'status']);
            $table->index(['center_id', 'created_at']);
            $table->index(['center_user_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('consultations');
    }
};
