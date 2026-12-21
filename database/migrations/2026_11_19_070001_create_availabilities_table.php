<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('availabilities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('trainer_id')->constrained('trainers');
            $table->foreignId('center_id')->constrained('centers');
            $table->string('day');
            $table->string('start_time', 5);
            $table->string('end_time', 5);
            $table->string('repeat_type');
            $table->unsignedInteger('slot_minutes');
            $table->date('started_on');
            $table->date('ended_on');
            $table->timestamps();

            $table->index(['trainer_id', 'day']);
            $table->index(['center_id', 'trainer_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('availabilities');
    }
};
