<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('conversation_reports', function (Blueprint $table) {
            // 신고한 사람에게 알린 조치 결과
            $table->string('result_message', 1000)->nullable();
            $table->dateTime('result_notified_at')->nullable();
            // 결과 안내 뒤 7일 안에 한 번 하는 이의제기와 그 답
            $table->string('appeal_reason', 1000)->nullable();
            $table->dateTime('appealed_at')->nullable();
            $table->string('appeal_result_message', 1000)->nullable();
            $table->dateTime('appeal_result_notified_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('conversation_reports', fn (Blueprint $table) => $table->dropColumn(['result_message', 'result_notified_at', 'appeal_reason', 'appealed_at', 'appeal_result_message', 'appeal_result_notified_at']));
    }
};
