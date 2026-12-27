<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('membership_pauses', function (Blueprint $table) {
            // 승인하면서 취소한 수업과 예약 [{scheduled_started_at, trainer_name}]
            $table->json('cancellations')->nullable();
            // 조기 해제로 돌려준 일수
            $table->unsignedInteger('returned_days')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('membership_pauses', fn (Blueprint $table) => $table->dropColumn(['cancellations', 'returned_days']));
    }
};
