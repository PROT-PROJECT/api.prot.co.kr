<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('lessons', function (Blueprint $table) {
            $table->string('satisfaction')->nullable()->after('ended_at');
            $table->dateTime('satisfaction_responded_at')->nullable()->after('satisfaction');
        });

        Schema::table('trainer_profiles', function (Blueprint $table) {
            $table->dateTime('satisfaction_checked_at')->nullable();
        });

        DB::table('messages')->where('type', 'REVIEW_REQUEST')->update(['type' => 'LESSON_ENDED']);
    }

    public function down(): void
    {
        DB::table('messages')->where('type', 'JOURNAL_ARRIVED')->delete();
        DB::table('messages')->where('type', 'LESSON_ENDED')->update(['type' => 'REVIEW_REQUEST']);

        Schema::table('trainer_profiles', function (Blueprint $table) {
            $table->dropColumn('satisfaction_checked_at');
        });

        Schema::table('lessons', function (Blueprint $table) {
            $table->dropColumn(['satisfaction', 'satisfaction_responded_at']);
        });
    }
};
