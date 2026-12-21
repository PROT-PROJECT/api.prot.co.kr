<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('lesson_keywords', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lesson_id')->constrained('lessons')->cascadeOnDelete();
            $table->string('keyword');
            $table->timestamps();

            $table->unique(['lesson_id', 'keyword']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lesson_keywords');
    }
};
