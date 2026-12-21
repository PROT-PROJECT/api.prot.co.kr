<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('coupons', function (Blueprint $table) {
            $table->id();
            $table->foreignId('center_id')->constrained('centers');
            $table->string('name', 50);
            $table->unsignedInteger('required_point');
            $table->unsignedInteger('discount_amount');
            $table->string('target');
            $table->unsignedInteger('min_payment_amount')->default(0);
            $table->unsignedInteger('valid_days');
            $table->unsignedInteger('monthly_limit')->nullable();
            $table->unsignedTinyInteger('is_visible')->default(1);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('coupon_pt_products', function (Blueprint $table) {
            $table->id();
            $table->foreignId('coupon_id')->constrained('coupons');
            $table->foreignId('pt_product_id')->constrained('pt_products');

            $table->unique(['coupon_id', 'pt_product_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('coupon_pt_products');
        Schema::dropIfExists('coupons');
    }
};
