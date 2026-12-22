<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // 수업일지 운동 기록. 수업을 시작할 때 루틴 구성 운동을 순서대로 옮긴다
        Schema::create('lesson_journal_exercises', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lesson_journal_id')->constrained('lesson_journals')->cascadeOnDelete();
            // 옮겨 온 루틴 구성 운동. 트레이너가 루틴을 고쳐 그 행을 지우면 비고 기록은 남는다
            $table->foreignId('routine_exercise_id')->nullable()->constrained('routine_exercises')->nullOnDelete();
            // 루틴이 바뀌어도 어떤 운동이었는지 남긴다
            $table->foreignId('exercise_id')->constrained('exercises');
            // 트레이너 코멘트 (최대 300자)
            $table->text('comment')->nullable();
            $table->unsignedBigInteger('order')->nullable();
            $table->timestamps();

            $table->index(['lesson_journal_id', 'order']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lesson_journal_exercises');
    }
};
