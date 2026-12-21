<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('pt_products', function (Blueprint $table) {
            $table->id();
            $table->foreignId('center_id')->constrained('centers');
            $table->foreignId('trainer_id')->constrained('trainers');
            $table->string('type');
            $table->string('name', 50);
            $table->string('subtitle', 50)->nullable();
            $table->unsignedInteger('lesson_count');
            $table->unsignedInteger('lesson_minutes')->default(60);
            $table->unsignedBigInteger('price');
            $table->unsignedInteger('valid_months');
            $table->boolean('is_visible')->default(true);
            $table->unsignedBigInteger('order')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pt_products');
    }
};
