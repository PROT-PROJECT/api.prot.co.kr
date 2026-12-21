<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('user_coupons', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users');
            $table->foreignId('center_id')->constrained('centers');
            $table->foreignId('coupon_id')->constrained('coupons');
            $table->string('exchange_key', 64);
            $table->string('name', 50);
            $table->unsignedInteger('required_point');
            $table->unsignedInteger('discount_amount');
            $table->string('target');
            $table->json('pt_products')->nullable();
            $table->unsignedInteger('min_payment_amount');
            $table->date('valid_until');
            $table->dateTime('issued_at');
            $table->dateTime('used_at')->nullable();
            $table->foreignId('payment_id')->nullable()->constrained('payments');
            $table->dateTime('revoked_at')->nullable();
            $table->string('revoke_reason', 100)->nullable();
            $table->foreignId('revoked_owner_id')->nullable()->constrained('owners');
            $table->dateTime('expire_notified_at')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'exchange_key']);
            $table->index(['user_id', 'center_id']);
            $table->index(['center_id', 'issued_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_coupons');
    }
};
