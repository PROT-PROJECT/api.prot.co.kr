<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('admin_access_requests', function (Blueprint $table) {
            // 신청한 열람 범위: 문의는 항목(CONTACT, PHOTOS), 대화는 메시지 구간. 예전 신청은 null (전부 열람)
            $table->json('items')->nullable();
            $table->dateTime('message_from')->nullable();
            $table->dateTime('message_until')->nullable();
            // 승인한 범위. 승인자가 신청보다 줄여 승인할 수 있다. 승인 전에는 null
            $table->json('approved_items')->nullable();
            $table->dateTime('approved_message_from')->nullable();
            $table->dateTime('approved_message_until')->nullable();
            // 승인이나 대기 신청을 거둔 이유 (null 은 정상 종료). ASSIGNEE_CHANGED 면 목록에서 담당 변경으로 보인다
            $table->string('end_reason', 30)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('admin_access_requests', function (Blueprint $table) {
            $table->dropColumn(['items', 'message_from', 'message_until', 'approved_items', 'approved_message_from', 'approved_message_until', 'end_reason']);
        });
    }
};
