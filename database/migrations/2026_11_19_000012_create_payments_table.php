<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('center_id')->constrained('centers');
            $table->foreignId('center_user_id')->constrained('center_users');
            // PT 결제면 담당 트레이너
            $table->foreignId('trainer_id')->nullable()->constrained('trainers')->nullOnDelete();
            $table->foreignId('membership_id')->nullable()->constrained('memberships')->nullOnDelete();
            $table->foreignId('pt_ticket_id')->nullable()->constrained('pt_tickets')->nullOnDelete();
            $table->string('product_name', 50);
            $table->unsignedBigInteger('amount');
            $table->string('method');
            // 할부 개월. 0 은 일시불
            $table->unsignedTinyInteger('installment_months')->default(0);
            $table->string('status');
            $table->dateTime('paid_at');
            $table->dateTime('refunded_at')->nullable();
            $table->unsignedBigInteger('refund_amount')->nullable();
            $table->timestamps();

            $table->index(['center_id', 'paid_at']);
            $table->index(['trainer_id', 'paid_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payments');
    }
};
