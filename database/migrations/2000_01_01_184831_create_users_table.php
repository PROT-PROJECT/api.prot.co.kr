<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name', 50);
            $table->string('nickname', 20)->nullable();
            $table->dateTime('nickname_changed_at')->nullable();
            $table->string('contact', 20);
            $table->foreignId('center_id')->nullable();
            $table->dateTime('terms_agreed_at')->nullable();
            $table->dateTime('marketing_agreed_at')->nullable();
            $table->string('withdraw_reason')->nullable();
            $table->softDeletes();
            $table->timestamps();

            $table->index('center_id');
            $table->index('contact');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('users');
    }
};
