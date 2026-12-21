<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('routines', function (Blueprint $table) {
            $table->text('memo')->nullable()->after('target_minutes');
            $table->json('repeat_weekdays')->nullable()->after('memo');
            $table->unsignedTinyInteger('is_start_alarm_on')->default(0)->after('repeat_weekdays');
            $table->string('start_alarm_time', 5)->nullable()->after('is_start_alarm_on');
        });
    }

    public function down(): void
    {
        Schema::table('routines', function (Blueprint $table) {
            $table->dropColumn(['memo', 'repeat_weekdays', 'is_start_alarm_on', 'start_alarm_time']);
        });
    }
};
