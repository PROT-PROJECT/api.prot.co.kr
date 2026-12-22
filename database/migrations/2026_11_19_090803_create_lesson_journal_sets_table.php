<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // 트레이너가 수업 중에 완료한 세트. 완료 시각은 created_at 이다 (09 WorkoutSet 과 같은 모양)
        Schema::create('lesson_journal_sets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lesson_journal_exercise_id')->constrained('lesson_journal_exercises')->cascadeOnDelete();
            // 완료한 루틴 세트. 트레이너가 루틴을 고쳐 세트를 지우면 비고 기록은 남는다
            $table->foreignId('routine_set_id')->nullable()->constrained('routine_sets')->nullOnDelete();
            // 실제 수행한 무게 kg (0 은 맨몸, 0.5kg 단위까지), 횟수
            $table->decimal('weight', 5, 1);
            $table->unsignedInteger('reps');
            $table->timestamps();

            // 같은 세트 완료가 동시에 두 번 들어와도 한 줄만 남는다. 자동 이름(68자)은 MySQL 인덱스 이름 제한 64자를 넘어 이름을 준다
            $table->unique(['lesson_journal_exercise_id', 'routine_set_id'], 'lesson_journal_sets_exercise_set_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lesson_journal_sets');
    }
};
