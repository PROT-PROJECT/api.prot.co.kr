<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('workouts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('center_id')->constrained('centers');
            $table->foreignId('center_user_id')->constrained('center_users');
            $table->foreignId('routine_id')->constrained('routines');
            $table->dateTime('started_at');
            $table->dateTime('ended_at')->nullable();
            $table->dateTime('paused_at')->nullable();
            $table->unsignedInteger('paused_seconds')->default(0);
            $table->timestamps();

            $table->index(['center_user_id', 'routine_id', 'started_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workouts');
    }
};
