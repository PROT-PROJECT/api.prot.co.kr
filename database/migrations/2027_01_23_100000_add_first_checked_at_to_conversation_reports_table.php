<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 담당 관리자가 신고를 처음 확인한 시각. 처리를 마친 시각(handled_at)과 따로 남긴다. 이 칸이 생기기 전에 확인한 신고는 비어 있다
return new class extends Migration {
    public function up(): void
    {
        Schema::table('conversation_reports', function (Blueprint $table) {
            $table->dateTime('first_checked_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('conversation_reports', function (Blueprint $table) {
            $table->dropColumn('first_checked_at');
        });
    }
};
