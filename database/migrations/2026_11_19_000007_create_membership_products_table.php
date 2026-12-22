<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('membership_products', function (Blueprint $table) {
            $table->id();
            $table->foreignId('center_id')->constrained('centers');
            $table->string('name', 50);
            $table->unsignedInteger('months');
            // 판매 가격은 숫자 10자리까지 받아 INT 최대값을 넘는다
            $table->unsignedBigInteger('price');
            $table->boolean('is_visible')->default(true);
            $table->unsignedBigInteger('order')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('membership_products');
    }
};
