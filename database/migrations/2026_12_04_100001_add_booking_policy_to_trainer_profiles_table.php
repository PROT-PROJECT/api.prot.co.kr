<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('trainer_profiles', function (Blueprint $table) {
            $table->boolean('allows_booking_reschedule')->default(true)->after('one_line_introduction');
            $table->boolean('allows_booking_cancel')->default(true)->after('allows_booking_reschedule');
        });
    }

    public function down(): void
    {
        Schema::table('trainer_profiles', function (Blueprint $table) {
            $table->dropColumn(['allows_booking_reschedule', 'allows_booking_cancel']);
        });
    }
};
