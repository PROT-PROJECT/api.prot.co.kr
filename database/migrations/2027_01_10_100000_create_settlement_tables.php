<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 지점별 정산 설정. 회원, 트레이너에게 가는 센터 응답에 섞이지 않게 centers 와 따로 둔다
        Schema::create('center_settlement_settings', function (Blueprint $table) {
            $table->unsignedBigInteger('center_id')->primary();
            // 마감 예정일: 다음 달 며칠 (1~28)
            $table->unsignedTinyInteger('closing_day')->default(5);
            $table->string('business_name', 100)->nullable();
            $table->text('contract_terms')->nullable();
            $table->timestamps();
        });

        // 지점별 트레이너 고용 형태, 지급률(%). 지급률을 정하지 않으면 마감할 수 없다
        Schema::create('trainer_pay_settings', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('center_id');
            $table->unsignedBigInteger('trainer_id');
            // EMPLOYEE 근로계약, FREELANCE 위탁계약
            $table->string('employment_type', 20)->nullable();
            $table->unsignedTinyInteger('pay_rate')->nullable();
            $table->timestamps();
            $table->unique(['center_id', 'trainer_id']);
        });

        // 대표가 이의가 있어 정산에서 빼 둔 수업
        Schema::create('settlement_holds', function (Blueprint $table) {
            $table->unsignedBigInteger('lesson_id')->primary();
            $table->string('reason', 200);
            $table->unsignedBigInteger('owner_id');
            $table->timestamps();
        });

        // 마감해 확정한 수업. 그때의 단가, 횟수, 지급률을 남겨 뒤에 바꿔도 금액이 그대로다
        Schema::create('settlement_items', function (Blueprint $table) {
            $table->unsignedBigInteger('lesson_id')->primary();
            $table->unsignedBigInteger('center_id');
            $table->unsignedBigInteger('trainer_id');
            $table->char('month', 7);
            $table->unsignedBigInteger('price');
            $table->unsignedInteger('lesson_count');
            $table->unsignedTinyInteger('pay_rate');
            $table->unsignedBigInteger('owner_id');
            $table->dateTime('closed_at');
            $table->index(['center_id', 'month']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('settlement_items');
        Schema::dropIfExists('settlement_holds');
        Schema::dropIfExists('trainer_pay_settings');
        Schema::dropIfExists('center_settlement_settings');
    }
};
