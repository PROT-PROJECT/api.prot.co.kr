<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('lessons', function (Blueprint $table) {
            $table->id();
            $table->foreignId('center_id')->constrained('centers');
            $table->foreignId('center_user_id')->constrained('center_users');
            $table->foreignId('trainer_id')->constrained('trainers');
            $table->foreignId('pt_ticket_id')->constrained('pt_tickets');
            $table->foreignId('pt_booking_id')->nullable();
            $table->unsignedInteger('round');
            $table->dateTime('scheduled_started_at');
            $table->dateTime('scheduled_ended_at');
            $table->dateTime('started_at')->nullable();
            $table->dateTime('ended_at')->nullable();
            $table->string('status');
            $table->boolean('is_late_canceled')->default(false);
            $table->text('memo')->nullable();
            $table->timestamps();

            $table->index(['trainer_id', 'scheduled_started_at']);
            $table->index(['center_user_id', 'scheduled_started_at']);
            $table->index(['center_id', 'scheduled_started_at']);
            $table->index(['status', 'scheduled_started_at']);
            $table->index(['status', 'ended_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lessons');
    }
};
