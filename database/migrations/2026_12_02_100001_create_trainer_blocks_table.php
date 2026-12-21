<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('trainer_blocks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('trainer_id')->constrained('trainers');
            $table->foreignId('user_id')->constrained('users');
            $table->timestamps();

            $table->unique(['trainer_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('trainer_blocks');
    }
};
