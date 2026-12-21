<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('center_facilities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('center_id')->constrained('centers')->cascadeOnDelete();
            $table->string('name', 20);
            $table->unsignedBigInteger('order')->nullable();
            $table->timestamps();

            $table->unique(['center_id', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('center_facilities');
    }
};
