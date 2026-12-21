<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('subscription_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('center_subscription_id')->constrained('center_subscriptions');
            $table->string('order_id', 64)->unique();
            $table->tinyInteger('is_scheduled');
            $table->date('period_started_on');
            $table->date('period_ended_on');
            $table->unsignedInteger('supply_amount');
            $table->unsignedInteger('tax_amount');
            $table->unsignedInteger('amount');
            $table->string('status', 20);
            $table->string('toss_payment_key', 200)->nullable();
            $table->string('receipt_url', 500)->nullable();
            $table->string('card_company', 50)->nullable();
            $table->string('card_number', 50)->nullable();
            $table->string('card_approval_number', 50)->nullable();
            $table->string('failure_code', 100)->nullable();
            $table->string('failure_message', 500)->nullable();
            $table->dateTime('paid_at')->nullable();
            $table->unsignedInteger('refund_amount')->nullable();
            $table->string('refund_reason', 200)->nullable();
            $table->dateTime('refunded_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_payments');
    }
};
