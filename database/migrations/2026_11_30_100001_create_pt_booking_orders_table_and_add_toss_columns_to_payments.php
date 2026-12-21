<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('pt_booking_orders', function (Blueprint $table) {
            $table->id();
            $table->string('order_id', 64)->unique();
            $table->foreignId('center_id')->constrained('centers');
            $table->foreignId('center_user_id')->constrained('center_users');
            $table->foreignId('trainer_id')->constrained('trainers');
            $table->foreignId('pt_product_id')->constrained('pt_products');
            $table->string('order_name', 50);
            $table->unsignedBigInteger('amount');
            $table->unsignedInteger('lesson_count');
            $table->unsignedInteger('lesson_minutes');
            $table->unsignedInteger('valid_months');
            $table->date('date');
            $table->string('start_time', 5);
            $table->json('purposes')->nullable();
            $table->text('description')->nullable();
            $table->string('toss_payment_key', 200)->nullable();
            $table->foreignId('pt_booking_id')->nullable()->constrained('pt_bookings')->nullOnDelete();
            $table->dateTime('confirmed_at')->nullable();
            $table->dateTime('closed_at')->nullable();
            $table->timestamps();

            $table->index(['confirmed_at', 'closed_at']);
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->foreignId('pt_booking_id')->nullable()->after('pt_ticket_id')->constrained('pt_bookings')->nullOnDelete();
            $table->string('toss_payment_key', 200)->nullable()->unique()->after('status');
            $table->string('toss_order_id', 64)->nullable()->after('toss_payment_key');
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropForeign(['pt_booking_id']);
            $table->dropUnique(['toss_payment_key']);
            $table->dropColumn(['pt_booking_id', 'toss_payment_key', 'toss_order_id']);
        });

        Schema::dropIfExists('pt_booking_orders');
    }
};
