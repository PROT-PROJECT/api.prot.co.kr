<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('conversation_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->constrained('conversations')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users');
            $table->foreignId('trainer_id')->nullable()->constrained('trainers');
            $table->string('reason');
            $table->dateTime('handled_at')->nullable();
            $table->timestamps();

            $table->index(['conversation_id', 'handled_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('conversation_reports');
    }
};
