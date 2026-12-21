<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->unsignedInteger('xp')->default(0);
            $table->unsignedInteger('attendance_count')->default(0);
            $table->string('representative_title')->nullable();
            $table->index('xp');
            $table->index('attendance_count');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['xp']);
            $table->dropIndex(['attendance_count']);
            $table->dropColumn(['xp', 'attendance_count', 'representative_title']);
        });
    }
};
