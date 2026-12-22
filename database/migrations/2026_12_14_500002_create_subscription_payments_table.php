<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 센터 이용요금 결제. 결제를 시도할 때마다 한 행이다 (고객 답 12-14)
//   order_id: 토스페이먼츠 주문번호이자 멱등키. is_scheduled: 예약 명령(subscriptions:charge)이 결제했으면 1, 대표가 화면에서 결제했으면 0
//   period_started_on, period_ended_on: 이 결제로 이용하는 기간. supply_amount, tax_amount, amount: 공급가액, 부가세, 결제 금액
//   card_company, card_number: 이 결제에 쓴 카드. card_approval_number: 카드 승인번호 (토스페이먼츠 영수증을 열 때 본인 확인에 넣는다)
//   failure_code, failure_message: 토스페이먼츠가 거절한 이유
return new class extends Migration {
    public function up(): void
    {
        Schema::create('subscription_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('center_subscription_id')->constrained('center_subscriptions');
            $table->string('order_id', 64)->unique();
            $table->tinyInteger('is_scheduled');
            $table->date('period_started_on');
            $table->date('period_ended_on');
            $table->unsignedInteger('supply_amount');
            $table->unsignedInteger('tax_amount');
            $table->unsignedInteger('amount');
            $table->string('status', 20);
            $table->string('toss_payment_key', 200)->nullable();
            $table->string('receipt_url', 500)->nullable();
            $table->string('card_company', 50)->nullable();
            $table->string('card_number', 50)->nullable();
            $table->string('card_approval_number', 50)->nullable();
            $table->string('failure_code', 100)->nullable();
            $table->string('failure_message', 500)->nullable();
            $table->dateTime('paid_at')->nullable();
            $table->unsignedInteger('refund_amount')->nullable();
            $table->string('refund_reason', 200)->nullable();
            $table->dateTime('refunded_at')->nullable();
            $table->timestamps();

            // 결과를 확인할 결제 찾기 (subscriptions:confirm-payments)와 관리자 목록의 상태 거르기
            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_payments');
    }
};
