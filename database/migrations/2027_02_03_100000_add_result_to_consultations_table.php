<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 상담 완료와 결과. 상태(status)는 그대로 두고 완료 시각으로 구분한다. 결과는 회원에게도 보이고, 회원이 처음 연 시각을 남겨 한 번만 자동으로 띄운다
        Schema::table('consultations', function (Blueprint $table) {
            $table->dateTime('completed_at')->nullable();
            $table->string('result', 1000)->nullable();
            $table->dateTime('result_recorded_at')->nullable();
            $table->dateTime('result_viewed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('consultations', function (Blueprint $table) {
            $table->dropColumn(['completed_at', 'result', 'result_recorded_at', 'result_viewed_at']);
        });
    }
};
