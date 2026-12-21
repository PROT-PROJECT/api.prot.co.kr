<?php

use App\Enums\ConsultationStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('consultations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('center_id')->constrained('centers');
            $table->foreignId('center_user_id')->constrained('center_users');
            $table->string('purpose');
            $table->dateTime('visited_at');
            $table->text('description')->nullable();
            $table->string('status')->default(ConsultationStatus::PENDING);
            $table->text('reject_reason')->nullable();
            $table->dateTime('answered_at')->nullable();
            $table->timestamps();

            $table->index(['center_id', 'visited_at']);
            $table->index(['center_id', 'status']);
            $table->index(['center_id', 'created_at']);
            $table->index(['center_user_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('consultations');
    }
};
