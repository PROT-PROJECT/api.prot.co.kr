<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // 루틴 세트. 구성 운동을 지우면 같이 지워진다
        Schema::create('routine_sets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('routine_exercise_id')->constrained('routine_exercises')->cascadeOnDelete();
            $table->unsignedBigInteger('order')->nullable();
            // RoutineSetType
            $table->string('type');
            // 목표 무게 kg. 0 은 맨몸, 0.5kg 단위까지 받는다 (정해야할것 09-D)
            $table->decimal('weight', 5, 1)->default(0);
            $table->unsignedInteger('reps');
            $table->timestamps();

            $table->index(['routine_exercise_id', 'order']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('routine_sets');
    }
};
