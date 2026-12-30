<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 탈퇴한 회원의 지점별 출석을 계정과 떼어 두는 곳. 이름과 입장, 퇴장 시각만 남기고 회원, 명부와 잇는 칸은 두지 않는다.
        // 보관 기간(config retention.check_in_days)이 지나면 check-ins:purge-retained 가 지운다
        Schema::create('check_in_retentions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('center_id')->index();
            $table->string('name');
            $table->dateTime('checked_in_at');
            $table->dateTime('checked_out_at')->nullable();
            $table->dateTime('archived_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('check_in_retentions');
    }
};
