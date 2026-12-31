<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 센터 공통 PT 상품. 트레이너별 상품(pt_products)과 달리 센터 전체가 쓰고 판매할 때 담당 트레이너를 고른다.
        // 이벤트는 상품에 붙은 기간(event_started_on~event_ended_on)과 추가 횟수(bonus_count)다
        Schema::create('center_pt_products', function (Blueprint $table) {
            $table->id();
            $table->foreignId('center_id')->constrained();
            $table->string('name', 50);
            $table->unsignedSmallInteger('valid_months');
            $table->unsignedSmallInteger('lesson_count');
            $table->unsignedInteger('unit_price');
            $table->unsignedSmallInteger('bonus_count')->default(0);
            $table->date('event_started_on')->nullable();
            $table->date('event_ended_on')->nullable();
            $table->boolean('is_visible')->default(true);
            $table->softDeletes();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('center_pt_products');
    }
};
