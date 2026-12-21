<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('lesson_journals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lesson_id')->unique()->constrained('lessons');
            $table->foreignId('routine_id')->nullable()->constrained('routines')->nullOnDelete();
            $table->string('body_part')->nullable();
            $table->text('review')->nullable();
            $table->dateTime('written_at')->nullable();
            $table->timestamps();

            $table->index('written_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lesson_journals');
    }
};
