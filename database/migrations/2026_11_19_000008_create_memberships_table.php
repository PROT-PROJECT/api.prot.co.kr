<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('memberships', function (Blueprint $table) {
            $table->id();
            $table->foreignId('center_id')->constrained('centers');
            $table->foreignId('center_user_id')->constrained('center_users');
            // 산 상품. 상품을 지워도 회원권은 산 때의 값(name, months, price)으로 남는다
            $table->foreignId('membership_product_id')->nullable()->constrained('membership_products')->nullOnDelete();
            $table->string('name', 50);
            $table->unsignedInteger('months');
            $table->unsignedBigInteger('price');
            $table->date('started_on');
            $table->date('ended_on');
            $table->dateTime('refunded_at')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('memberships');
    }
};
