<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('pt_booking_orders', function (Blueprint $table) {
            $table->string('cancel_policy')->nullable()->after('description');
            $table->unsignedTinyInteger('cancel_hours')->nullable()->after('cancel_policy');
        });
    }

    public function down(): void
    {
        Schema::table('pt_booking_orders', function (Blueprint $table) {
            $table->dropColumn(['cancel_policy', 'cancel_hours']);
        });
    }
};
