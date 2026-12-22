<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('trainer_users', function (Blueprint $table) {
            $table->id();
            $table->foreignId('trainer_id')->constrained('trainers')->cascadeOnDelete();
            $table->foreignId('center_user_id')->constrained('center_users')->cascadeOnDelete();
            $table->string('source');
            $table->text('coaching_memo')->nullable();
            $table->dateTime('memo_updated_at')->nullable();
            $table->timestamps();

            $table->unique(['trainer_id', 'center_user_id']);
            // 이번 달 담당 회원 증감
            $table->index(['trainer_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('trainer_users');
    }
};
