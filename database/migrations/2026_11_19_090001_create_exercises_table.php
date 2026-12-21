<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('exercises', function (Blueprint $table) {
            $table->id();
            $table->string('name', 50);
            $table->string('equipment', 50)->nullable();
            $table->string('part');
            $table->unsignedBigInteger('order')->nullable();
            $table->softDeletes();
            $table->timestamps();

            $table->index('part');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('exercises');
    }
};
