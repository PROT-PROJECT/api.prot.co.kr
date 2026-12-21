<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('owners', function (Blueprint $table) {
            $table->id();
            $table->string('name', 50);
            $table->string('contact', 20);
            $table->string('email')->unique();
            $table->string('password');
            $table->foreignId('center_id')->nullable();
            $table->dateTime('terms_agreed_at')->nullable();
            $table->softDeletes();
            $table->timestamps();

            $table->index('contact');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('owners');
    }
};
