<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // 파기한 탈퇴 계정의 익명 통계. 계정, 지점, 직접 쓴 글은 남기지 않는다
    public function up(): void
    {
        Schema::create('withdraw_stats', function (Blueprint $table) {
            $table->id();
            $table->string('month', 7);
            $table->string('account_type', 20);
            $table->string('reason', 50)->default('');
            $table->unsignedInteger('count')->default(0);
            $table->unique(['month', 'account_type', 'reason']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('withdraw_stats');
    }
};
