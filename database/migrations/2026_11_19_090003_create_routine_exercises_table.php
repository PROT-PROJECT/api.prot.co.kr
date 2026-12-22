<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // 루틴 구성 운동. 루틴을 고칠 때 빠진 행은 지운다 (기록은 WorkoutSet 이 exercise_id 로 남긴다)
        Schema::create('routine_exercises', function (Blueprint $table) {
            $table->id();
            $table->foreignId('routine_id')->constrained('routines');
            $table->foreignId('exercise_id')->constrained('exercises');
            $table->unsignedBigInteger('order')->nullable();
            // 휴식(초), 템포, 목표 RPE 는 세트마다가 아니라 운동마다 둔다 (정해야할것 09-B)
            $table->unsignedInteger('rest_seconds')->nullable();
            $table->string('tempo', 30)->nullable();
            $table->unsignedTinyInteger('target_rpe')->nullable();
            // 운동별 코멘트. 회원 루틴 진행의 포커스 포인트는 이 글을 줄마다 나눈 것이다 (정해야할것 09-C)
            $table->text('comment')->nullable();
            $table->timestamps();

            $table->index(['routine_id', 'order']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('routine_exercises');
    }
};
