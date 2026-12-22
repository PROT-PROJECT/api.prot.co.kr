<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // 트레이너가 회원마다 짠 루틴 (화면 이름 회원 일지)
        Schema::create('routines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('center_id')->constrained('centers');
            $table->foreignId('center_user_id')->constrained('center_users');
            // 작성한 트레이너
            $table->foreignId('trainer_id')->constrained('trainers');
            $table->string('title', 50);
            // 부위, 난이도, 목표 시간은 임시저장일 때만 비어 있을 수 있다
            $table->string('body_part')->nullable();
            $table->string('difficulty')->nullable();
            $table->unsignedInteger('target_minutes')->nullable();
            $table->boolean('is_draft')->default(false);
            $table->softDeletes();
            $table->timestamps();

            // 회원 루틴 목록, 트레이너 회원 루틴 목록
            $table->index(['center_user_id', 'is_draft']);
            $table->index(['trainer_id', 'center_user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('routines');
    }
};
