<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 회원앱 PT 예약 신청 때의 토스페이먼츠 결제 (사용자 지시 11-30, 정해야할것 00-5, 07-9)
// pt_booking_orders: 결제창을 띄우기 전에 서버가 정한 주문 (금액, 상품 값, 신청할 일정). 결제 승인 때 이 값으로 금액을 맞춰 보고 신청을 만들고, 수락 때 이 상품 값으로 이용권을 만든다
// payments.pt_booking_id: 신청 때 결제한 신청. 수락하면 생긴 이용권을 pt_ticket_id 에 잇고, 수락 전에 반려되거나 취소되면 토스 결제를 취소한다
// payments.toss_payment_key, toss_order_id: 토스페이먼츠로 받은 결제의 결제 키와 주문번호. 대표가 현장 결제로 기록한 결제는 null 이다
return new class extends Migration {
    public function up(): void
    {
        Schema::create('pt_booking_orders', function (Blueprint $table) {
            $table->id();
            // 토스페이먼츠 orderId (영문, 숫자 6 ~ 64자)
            $table->string('order_id', 64)->unique();
            $table->foreignId('center_id')->constrained('centers');
            $table->foreignId('center_user_id')->constrained('center_users');
            $table->foreignId('trainer_id')->constrained('trainers');
            $table->foreignId('pt_product_id')->constrained('pt_products');
            // 주문 때의 상품 값. 결제창 주문명(상품명), 서버가 정한 결제 금액(가격)과 수락 때 이용권을 만들 횟수, 1회 시간, 유효 개월이다.
            // 결제한 뒤 트레이너나 대표가 상품을 고쳐도 결제한 값으로 이용권을 만든다
            $table->string('order_name', 50);
            $table->unsignedBigInteger('amount');
            $table->unsignedInteger('lesson_count');
            $table->unsignedInteger('lesson_minutes');
            $table->unsignedInteger('valid_months');
            // 신청할 날짜, 시작 시각('HH:MM'), 운동 목적, 요청 사항 (예약 신청과 같은 값)
            $table->date('date');
            $table->string('start_time', 5);
            $table->json('purposes')->nullable();
            $table->text('description')->nullable();
            // 결제창이 돌려준 결제 키. 토스 승인을 부르기 전에 남겨 승인 결과를 받지 못해도 어느 결제인지 찾을 수 있게 한다
            $table->string('toss_payment_key', 200)->nullable();
            // 결제를 승인해 만든 신청과 그 시각. 값이 있으면 다시 승인하지 않고 그 신청을 돌려준다. 관리자가 신청을 지우면 신청만 비운다
            $table->foreignId('pt_booking_id')->nullable()->constrained('pt_bookings')->nullOnDelete();
            $table->dateTime('confirmed_at')->nullable();
            // 승인하지 않고 끝낸 시각. 승인 뒤 신청으로 남기지 못해 토스 결제를 취소했거나, 토스에서 승인되지 않은 것을 확인했다.
            // 결제 키가 있는데 승인도 끝냄도 없는 주문은 결과를 모르는 결제라 payments:close-unconfirmed-orders 가 토스에 물어 끝낸다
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
