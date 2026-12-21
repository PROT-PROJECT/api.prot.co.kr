<?php

use App\Enums\PtCancelPolicy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('centers', function (Blueprint $table) {
            $table->string('booking_cancel_policy')->default(PtCancelPolicy::PREVIOUS_DAY)->after('introduction');
            $table->unsignedTinyInteger('booking_cancel_hours')->nullable()->after('booking_cancel_policy');
        });

        Schema::table('pt_bookings', function (Blueprint $table) {
            $table->string('cancel_policy')->nullable()->after('description');
            $table->unsignedTinyInteger('cancel_hours')->nullable()->after('cancel_policy');
        });
    }

    public function down(): void
    {
        Schema::table('pt_bookings', function (Blueprint $table) {
            $table->dropColumn(['cancel_policy', 'cancel_hours']);
        });

        Schema::table('centers', function (Blueprint $table) {
            $table->dropColumn(['booking_cancel_policy', 'booking_cancel_hours']);
        });
    }
};
