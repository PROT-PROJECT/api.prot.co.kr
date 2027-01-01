<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 시간 변경을 승인하면 수업 시각이 바뀌므로, 승인 상세에 보일 바꾸기 전 시각을 요청에 남긴다 (새 서버가 쓴다)
        Schema::table('lesson_requests', function (Blueprint $table) {
            $table->dateTime('previous_started_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('lesson_requests', function (Blueprint $table) {
            $table->dropColumn('previous_started_at');
        });
    }
};
