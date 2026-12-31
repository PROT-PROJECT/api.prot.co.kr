<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // PT 신청 취소, 반려, 승인 마감의 결제 취소가 마지막으로 실패한 때와 이유. 환불에 성공하면 비운다
        Schema::table('payments', function (Blueprint $table) {
            $table->dateTime('refund_failed_at')->nullable();
            $table->string('refund_failure', 500)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropColumn(['refund_failed_at', 'refund_failure']);
        });
    }
};
