<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('center_trainers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('center_id')->constrained('centers')->cascadeOnDelete();
            $table->foreignId('trainer_id')->constrained('trainers')->cascadeOnDelete();
            $table->string('status');
            // 입사일 (소속을 더한 날)
            $table->date('joined_on');
            $table->timestamps();

            $table->unique(['center_id', 'trainer_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('center_trainers');
    }
};
