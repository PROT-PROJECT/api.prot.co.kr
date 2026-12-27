<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('membership_pauses', function (Blueprint $table) {
            $table->string('retro_reason', 200)->nullable();
            $table->timestamp('released_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('membership_pauses', fn (Blueprint $table) => $table->dropColumn(['retro_reason', 'released_at']));
    }
};
