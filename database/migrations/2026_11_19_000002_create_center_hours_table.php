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
