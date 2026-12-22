<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // 회원, 트레이너의 대화 신고 (12, 사용자 지시 12-14 Apple 1.2 심사 대응)
        Schema::create('conversation_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->constrained('conversations')->cascadeOnDelete();
            // 신고한 사람. 회원과 트레이너 중 하나만 채운다.
            // 처리한 뒤에는 같은 대화를 다시 신고할 수 있어 unique 를 두지 않고, 신고할 때 대화 행을 잡고 처리하기 전의 신고가 있는지 본다 (Conversation::reportBy)
            $table->foreignId('user_id')->nullable()->constrained('users');
            $table->foreignId('trainer_id')->nullable()->constrained('trainers');
            // 신고 사유 ConversationReportReason
            $table->string('reason');
            // 관리자가 처리를 마친 시각. 비어 있으면 처리 전이다
            $table->dateTime('handled_at')->nullable();
            $table->timestamps();

            $table->index(['conversation_id', 'handled_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('conversation_reports');
    }
};
