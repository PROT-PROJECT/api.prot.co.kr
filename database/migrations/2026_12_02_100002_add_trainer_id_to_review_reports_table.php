<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('review_reports', function (Blueprint $table) {
            $table->foreignId('user_id')->nullable()->change();
        });

        Schema::table('review_reports', function (Blueprint $table) {
            $table->foreignId('trainer_id')->nullable()->after('user_id')->constrained('trainers');

            $table->unique(['review_id', 'trainer_id']);
        });
    }

    public function down(): void
    {
        Schema::table('review_reports', function (Blueprint $table) {
            $table->dropUnique(['review_id', 'trainer_id']);
            $table->dropConstrainedForeignId('trainer_id');
        });

        DB::table('review_reports')->whereNull('user_id')->delete();

        Schema::table('review_reports', function (Blueprint $table) {
            $table->foreignId('user_id')->nullable(false)->change();
        });
    }
};
