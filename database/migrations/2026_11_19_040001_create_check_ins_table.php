<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('check_ins', function (Blueprint $table) {
            $table->id();
            $table->foreignId('center_id')->constrained('centers');
            $table->foreignId('center_user_id')->constrained('center_users');
            $table->dateTime('checked_in_at');
            $table->dateTime('checked_out_at')->nullable();
            $table->date('checked_in_on');
            $table->timestamps();

            $table->unique(['center_user_id', 'checked_in_on']);
            $table->index(['center_id', 'checked_in_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('check_ins');
    }
};
