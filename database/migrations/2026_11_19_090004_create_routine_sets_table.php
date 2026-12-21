<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('routine_sets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('routine_exercise_id')->constrained('routine_exercises')->cascadeOnDelete();
            $table->unsignedBigInteger('order')->nullable();
            $table->string('type');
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
