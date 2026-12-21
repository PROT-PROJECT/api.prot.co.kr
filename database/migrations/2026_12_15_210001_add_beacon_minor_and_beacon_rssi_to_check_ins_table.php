<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('check_ins', function (Blueprint $table) {
            $table->unsignedSmallInteger('beacon_minor')->nullable()->after('method');
            $table->smallInteger('beacon_rssi')->nullable()->after('beacon_minor');
        });
    }

    public function down(): void
    {
        Schema::table('check_ins', function (Blueprint $table) {
            $table->dropColumn(['beacon_minor', 'beacon_rssi']);
        });
    }
};
