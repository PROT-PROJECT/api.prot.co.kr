<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('pt_booking_orders', function (Blueprint $table) {
            $table->foreignId('user_coupon_id')->nullable()->after('amount')->constrained('user_coupons');
            $table->unsignedInteger('discount_amount')->default(0)->after('user_coupon_id');
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->foreignId('user_coupon_id')->nullable()->after('amount')->constrained('user_coupons');
            $table->unsignedInteger('discount_amount')->default(0)->after('user_coupon_id');
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropForeign(['user_coupon_id']);
            $table->dropColumn(['user_coupon_id', 'discount_amount']);
        });

        Schema::table('pt_booking_orders', function (Blueprint $table) {
            $table->dropForeign(['user_coupon_id']);
            $table->dropColumn(['user_coupon_id', 'discount_amount']);
        });
    }
};
