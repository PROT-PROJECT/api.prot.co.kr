<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 환불 기록 항목. 접수일, 담당 지점, 검토 결과, 사용분, 공제 근거, 환불액, 처리일을 적어 두는 칸이다 (자동 계산식은 없고 결제는 바꾸지 않는다)
        Schema::table('refund_records', function (Blueprint $table) {
            $table->date('received_on')->nullable();
            $table->unsignedBigInteger('charge_center_id')->nullable();
            $table->string('review_result', 500)->nullable();
            $table->string('used_portion', 500)->nullable();
            $table->string('deduction_basis', 1000)->nullable();
            $table->unsignedBigInteger('refund_amount')->nullable();
            $table->date('processed_on')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('refund_records', function (Blueprint $table) {
            $table->dropColumn(['received_on', 'charge_center_id', 'review_result', 'used_portion', 'deduction_basis', 'refund_amount', 'processed_on']);
        });
    }
};
