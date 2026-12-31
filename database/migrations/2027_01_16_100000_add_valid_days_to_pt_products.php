<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// PT 기간: valid_days 가 null 이면 개월 상품(valid_months), 0 이면 기간 없음, N 이면 N일 (시작일이 1일 차)
return new class extends Migration {
    public function up(): void
    {
        foreach (['pt_products', 'pt_booking_orders'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->unsignedInteger('valid_days')->nullable()->after('valid_months');
            });
        }
    }

    public function down(): void
    {
        foreach (['pt_products', 'pt_booking_orders'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropColumn('valid_days'));
        }
    }
};
