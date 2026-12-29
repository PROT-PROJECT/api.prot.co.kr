<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * 긴급 신고 문자를 언제 보냈는지 남긴다. 보내는 일은 Spring 이 한다 (PHP 는 읽지 않는다).
 * assigned_admin_id 는 처음 알릴 때의 담당자다. 그 뒤에 담당자가 바뀌면 확인한 것으로 보고 다시 알리지 않는다.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('urgent_report_alerts', function (Blueprint $table) {
            $table->foreignId('report_id')->primary()->constrained('conversation_reports')->cascadeOnDelete();
            $table->unsignedBigInteger('assigned_admin_id')->nullable();
            $table->dateTime('admin_sent_at')->nullable();
            $table->dateTime('owner_sent_at')->nullable();
            $table->dateTime('reminded_at')->nullable();
            $table->unsignedTinyInteger('attempts')->default(0);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('urgent_report_alerts');
    }
};
