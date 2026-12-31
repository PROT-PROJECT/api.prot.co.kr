<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // 관리자 로그인과 계정·권한 변경 기록. 지우지 않는다. 계정을 지워도 남게 외래키를 두지 않는다
        Schema::create('admin_activity_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('admin_id')->index();
            $table->string('action', 30);
            $table->unsignedBigInteger('target_admin_id')->nullable();
            $table->string('old_role', 30)->nullable();
            $table->string('new_role', 30)->nullable();
            $table->string('ip', 45)->nullable();
            $table->dateTime('created_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admin_activity_logs');
    }
};
