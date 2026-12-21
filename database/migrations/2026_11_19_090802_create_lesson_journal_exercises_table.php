<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('lesson_journal_exercises', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lesson_journal_id')->constrained('lesson_journals')->cascadeOnDelete();
            $table->foreignId('routine_exercise_id')->nullable()->constrained('routine_exercises')->nullOnDelete();
            $table->foreignId('exercise_id')->constrained('exercises');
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
