<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('trainer_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('trainer_id')->unique()->constrained('trainers');
            $table->unsignedSmallInteger('career_started_year')->nullable();
            $table->json('specialties')->nullable();
            $table->text('introduction')->nullable();
            $table->string('one_line_introduction', 80)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('trainer_profiles');
    }
};
