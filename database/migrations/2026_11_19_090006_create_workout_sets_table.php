<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // 회원이 완료한 세트. 완료 시각은 created_at 이다
        Schema::create('workout_sets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workout_id')->constrained('workouts');
            // 트레이너가 루틴을 고쳐 세트를 지우면 비고 기록은 남는다
            $table->foreignId('routine_set_id')->nullable()->constrained('routine_sets')->nullOnDelete();
            // 루틴이 바뀌어도 어떤 운동이었는지 남긴다
            $table->foreignId('exercise_id')->constrained('exercises');
            // 실제 수행한 무게 kg, 횟수
            $table->decimal('weight', 5, 1);
            $table->unsignedInteger('reps');
            $table->timestamps();

            // 같은 세트 완료가 동시에 두 번 들어와도 한 줄만 남는다
            $table->unique(['workout_id', 'routine_set_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workout_sets');
    }
};
