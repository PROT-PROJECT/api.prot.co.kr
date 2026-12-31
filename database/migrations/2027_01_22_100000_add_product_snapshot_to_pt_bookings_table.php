<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 결제 없이 신청한 상품의 신청 때 값. 신청 뒤 상품을 고쳐도 이 값으로 이용권을 만든다
        Schema::table('pt_bookings', function (Blueprint $table) {
            $table->json('product_snapshot')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('pt_bookings', function (Blueprint $table) {
            $table->dropColumn('product_snapshot');
        });
    }
};
