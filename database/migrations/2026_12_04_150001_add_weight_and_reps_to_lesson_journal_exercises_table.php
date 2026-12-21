<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('lesson_journal_exercises', function (Blueprint $table) {
            $table->decimal('weight', 5, 1)->nullable()->after('comment');
            $table->unsignedInteger('reps')->nullable()->after('weight');
        });
    }

    public function down(): void
    {
        Schema::table('lesson_journal_exercises', function (Blueprint $table) {
            $table->dropColumn(['weight', 'reps']);
        });
    }
};
