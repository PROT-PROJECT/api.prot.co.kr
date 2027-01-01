<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversation_reports', function (Blueprint $table) {
            $table->string('detail', 1000)->nullable()->after('reason');
            $table->dateTime('range_started_at')->nullable()->after('detail');
            $table->dateTime('range_ended_at')->nullable()->after('range_started_at');
            $table->unsignedInteger('range_message_count')->nullable()->after('range_ended_at');
        });
    }

    public function down(): void
    {
        Schema::table('conversation_reports', function (Blueprint $table) {
            $table->dropColumn(['detail', 'range_started_at', 'range_ended_at', 'range_message_count']);
        });
    }
};
