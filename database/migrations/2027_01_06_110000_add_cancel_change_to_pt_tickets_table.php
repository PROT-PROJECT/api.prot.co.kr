<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pt_tickets', function (Blueprint $table) {
            // 지점이 기존 이용권에 요청한 취소 규정 변경과 회원의 답 {cancel_policy, cancel_hours, is_restorable, effective_on, reason, requested_at, is_agreed, answered_at}
            $table->json('cancel_change')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('pt_tickets', function (Blueprint $table) {
            $table->dropColumn('cancel_change');
        });
    }
};
