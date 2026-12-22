<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('pt_tickets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('center_id')->constrained('centers');
            $table->foreignId('center_user_id')->constrained('center_users');
            // 담당 트레이너
            $table->foreignId('trainer_id')->constrained('trainers');
            // 산 상품. 상품을 지워도 이용권은 산 때의 값으로 남는다
            $table->foreignId('pt_product_id')->nullable()->constrained('pt_products')->nullOnDelete();
            $table->string('name', 50);
            $table->string('type');
            $table->unsignedInteger('lesson_count');
            $table->unsignedInteger('lesson_minutes');
            $table->unsignedBigInteger('price');
            $table->date('started_on');
            $table->date('expired_on');
            $table->dateTime('refunded_at')->nullable();
            $table->softDeletes();
            $table->timestamps();

            // 대시보드 PT 등록 건수
            $table->index(['center_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pt_tickets');
    }
};
