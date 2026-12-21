<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('trainers', function (Blueprint $table) {
            $table->id();
            $table->string('name', 50);
            $table->string('contact', 20);
            $table->string('gender');
            $table->string('trainer_code', 5)->unique();
            $table->foreignId('center_id')->nullable();
            $table->dateTime('terms_agreed_at')->nullable();
            $table->dateTime('marketing_agreed_at')->nullable();
            $table->softDeletes();
            $table->timestamps();

            $table->index('contact');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('trainers');
    }
};
