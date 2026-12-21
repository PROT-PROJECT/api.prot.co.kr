<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('workouts', function (Blueprint $table) {
            $table->foreignId('routine_id')->nullable()->change();
            $table->json('types')->nullable()->after('paused_seconds');
        });
    }

    public function down(): void
    {
        Schema::table('workouts', function (Blueprint $table) {
            $table->dropColumn('types');
        });

        DB::table('workout_sets')->whereIn('workout_id', DB::table('workouts')->whereNull('routine_id')->select('id'))->delete();
        DB::table('workouts')->whereNull('routine_id')->delete();

        Schema::table('workouts', function (Blueprint $table) {
            $table->foreignId('routine_id')->nullable(false)->change();
        });
    }
};
