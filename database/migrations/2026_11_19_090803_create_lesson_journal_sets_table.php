<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('lesson_journal_sets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lesson_journal_exercise_id')->constrained('lesson_journal_exercises')->cascadeOnDelete();
            $table->foreignId('routine_set_id')->nullable()->constrained('routine_sets')->nullOnDelete();
            $table->decimal('weight', 5, 1);
            $table->unsignedInteger('reps');
            $table->timestamps();

            $table->unique(['lesson_journal_exercise_id', 'routine_set_id'], 'lesson_journal_sets_exercise_set_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lesson_journal_sets');
    }
};
