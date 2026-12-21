<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('lesson_journals', function (Blueprint $table) {
            $table->dateTime('saved_at')->nullable()->after('review');
        });

        DB::table('lesson_journals')->whereNotNull('written_at')->update(['saved_at' => DB::raw('written_at')]);
    }

    public function down(): void
    {
        Schema::table('lesson_journals', function (Blueprint $table) {
            $table->dropColumn('saved_at');
        });
    }
};
