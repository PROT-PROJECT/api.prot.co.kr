<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('center_hours', function (Blueprint $table) {
            $table->id();
            $table->foreignId('center_id')->constrained('centers')->cascadeOnDelete();
            $table->string('type');
            $table->string('day');
            // HH:MM 글자로 저장하고 글자끼리 비교한다. end_time 은 24:00 까지 받는다
            $table->string('start_time', 5);
            $table->string('end_time', 5);
            $table->boolean('is_closed')->default(false);
            $table->timestamps();

            $table->unique(['center_id', 'type', 'day']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('center_hours');
    }
};
