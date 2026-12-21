<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('routine_exercises', function (Blueprint $table) {
            $table->id();
            $table->foreignId('routine_id')->constrained('routines');
            $table->foreignId('exercise_id')->constrained('exercises');
            $table->unsignedBigInteger('order')->nullable();
            $table->unsignedInteger('rest_seconds')->nullable();
            $table->string('tempo', 30)->nullable();
            $table->unsignedTinyInteger('target_rpe')->nullable();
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
