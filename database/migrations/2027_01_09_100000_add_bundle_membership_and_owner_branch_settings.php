<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('membership_products', function (Blueprint $table) {
            // 통합 회원권: 이 상품을 팔면 같은 대표의 이 지점에도 같은 기간의 회원권을 만든다
            $table->unsignedBigInteger('partner_center_id')->nullable();
        });

        Schema::table('memberships', function (Blueprint $table) {
            // 통합 회원권: 판매 지점 회원권의 id. 두 행이 같은 값을 갖고 결제는 판매 지점 행에만 남긴다
            $table->unsignedBigInteger('bundle_id')->nullable()->index();
            // 다른 지점에 회원 정보를 넘기는 동의를 대표가 확인한 시각 (이용 지점 행)
            $table->dateTime('partner_consented_at')->nullable();
        });

        Schema::table('centers', function (Blueprint $table) {
            // 같은 종류 이용권이 여러 장일 때 휴회. BLOCK: 막는다, EXTEND: 지금 이용권을 늘리고 다음 이용권을 뒤로 민다
            $table->string('multi_pause_rule', 20)->default('BLOCK');
            $table->text('refund_policy')->nullable();
        });

        // 해지·환불 진행 기록. 고치거나 지우지 않고 쌓는다
        Schema::create('refund_records', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('payment_id')->index();
            // RECEIVED 접수, REVIEWING 검토 중, DONE 처리 완료, REJECTED 환불 불가
            $table->string('status', 20);
            $table->string('memo', 1000);
            $table->unsignedBigInteger('used_center_id')->nullable();
            $table->unsignedBigInteger('owner_id');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('refund_records');

        Schema::table('centers', function (Blueprint $table) {
            $table->dropColumn(['multi_pause_rule', 'refund_policy']);
        });

        Schema::table('memberships', function (Blueprint $table) {
            $table->dropIndex(['bundle_id']);
            $table->dropColumn(['bundle_id', 'partner_consented_at']);
        });

        Schema::table('membership_products', function (Blueprint $table) {
            $table->dropColumn('partner_center_id');
        });
    }
};
