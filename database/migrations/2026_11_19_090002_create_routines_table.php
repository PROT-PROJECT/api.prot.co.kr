<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('routines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('center_id')->constrained('centers');
            $table->foreignId('center_user_id')->constrained('center_users');
            $table->foreignId('trainer_id')->constrained('trainers');
            $table->string('title', 50);
            $table->string('body_part')->nullable();
            $table->string('difficulty')->nullable();
            $table->unsignedInteger('target_minutes')->nullable();
            $table->boolean('is_draft')->default(false);
            $table->softDeletes();
            $table->timestamps();

            $table->index(['center_user_id', 'is_draft']);
            $table->index(['trainer_id', 'center_user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('routines');
    }
};
