<?php

use App\Enums\PtBookingStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('pt_bookings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('center_id')->constrained('centers');
            $table->foreignId('center_user_id')->constrained('center_users');
            $table->foreignId('trainer_id')->constrained('trainers');
            $table->foreignId('pt_product_id')->nullable()->constrained('pt_products');
            $table->foreignId('pt_ticket_id')->nullable()->constrained('pt_tickets');
            $table->string('product_name', 50);
            $table->unsignedInteger('lesson_minutes');
            $table->dateTime('scheduled_started_at');
            $table->dateTime('scheduled_ended_at');
            $table->json('purposes')->nullable();
            $table->text('description')->nullable();
            $table->string('status')->default(PtBookingStatus::PENDING);
            $table->dateTime('responded_at')->nullable();
            $table->dateTime('canceled_at')->nullable();
            $table->dateTime('rescheduled_at')->nullable();
            $table->timestamps();

            $table->index(['trainer_id', 'status', 'scheduled_started_at']);
            $table->index(['center_id', 'trainer_id', 'status']);
            $table->index(['center_user_id', 'created_at']);
            $table->index(['pt_ticket_id', 'status']);
        });

        Schema::table('lessons', function (Blueprint $table) {
            $table->foreign('pt_booking_id')->references('id')->on('pt_bookings');
        });
    }

    public function down(): void
    {
        Schema::table('lessons', function (Blueprint $table) {
            $table->dropForeign(['pt_booking_id']);
        });

        Schema::dropIfExists('pt_bookings');
    }
};
