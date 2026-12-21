<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('center_id')->constrained('centers');
            $table->foreignId('center_user_id')->constrained('center_users');
            $table->foreignId('trainer_id')->constrained('trainers');
            $table->foreignId('lesson_id')->unique()->constrained('lessons');
            $table->text('content');
            $table->unsignedTinyInteger('rating')->nullable();
            $table->json('tags')->nullable();
            $table->text('reply')->nullable();
            $table->dateTime('replied_at')->nullable();
            $table->boolean('is_private')->default(false);
            $table->timestamps();

            $table->index(['trainer_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reviews');
    }
};
