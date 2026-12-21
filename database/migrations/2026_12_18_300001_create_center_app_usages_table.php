<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('center_app_usages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('center_id')->constrained('centers');
            $table->foreignId('center_user_id')->constrained('center_users')->cascadeOnDelete();
            $table->string('platform');
            $table->date('used_on');
            $table->timestamps();

            $table->unique(['center_user_id', 'used_on', 'platform']);
            $table->index(['center_id', 'used_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('center_app_usages');
    }
};
