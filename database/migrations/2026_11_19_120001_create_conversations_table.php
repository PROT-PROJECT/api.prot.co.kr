<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('conversations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('center_id')->constrained('centers');
            $table->string('type');
            $table->foreignId('center_user_id')->nullable()->constrained('center_users');
            $table->foreignId('trainer_id')->nullable()->constrained('trainers');
            $table->timestamps();

            $table->index(['center_id', 'type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('conversations');
    }
};
