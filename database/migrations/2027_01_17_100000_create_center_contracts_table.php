<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 지점별 이용요금 계약 조건. 이용 시작일부터 free_months 는 무상, 그 뒤 discount_months 는 할인 금액, 그 뒤는 정가다. 금액은 공급가액(부가세 별도)이다.
// 조건을 바꾸면 이전 행에 canceled_at 을 남기고 새 행을 만든다. 대표의 동의(agreed_at, agreed_owner_id)는 그 행의 조건에만 한 것이다
return new class extends Migration {
    public function up(): void
    {
        Schema::create('center_contracts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('center_id')->constrained('centers');
            $table->date('usage_started_on');
            $table->unsignedTinyInteger('free_months');
            $table->unsignedTinyInteger('discount_months');
            $table->unsignedInteger('discount_supply_amount')->nullable();
            $table->unsignedInteger('regular_supply_amount');
            $table->unsignedBigInteger('admin_id');
            $table->dateTime('agreed_at')->nullable();
            $table->unsignedBigInteger('agreed_owner_id')->nullable();
            $table->dateTime('canceled_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('center_contracts');
    }
};
