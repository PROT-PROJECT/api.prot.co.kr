<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('workout_sets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workout_id')->constrained('workouts');
            $table->foreignId('routine_set_id')->nullable()->constrained('routine_sets')->nullOnDelete();
            $table->foreignId('exercise_id')->constrained('exercises');
            $table->decimal('weight', 5, 1);
            $table->unsignedInteger('reps');
            $table->timestamps();

            $table->unique(['workout_id', 'routine_set_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workout_sets');
    }
};
