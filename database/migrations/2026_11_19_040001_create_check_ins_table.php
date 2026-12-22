<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('check_ins', function (Blueprint $table) {
            $table->id();
            $table->foreignId('center_id')->constrained('centers');
            $table->foreignId('center_user_id')->constrained('center_users');
            $table->dateTime('checked_in_at');
            // 퇴장 전은 null. 체크아웃 없이 날이 지나면 null 로 남는다 (정해야할것 04-A)
            $table->dateTime('checked_out_at')->nullable();
            // checked_in_at 의 날짜. 하루 한 번 입장 제약과 달력 조회에 쓴다
            $table->date('checked_in_on');
            $table->timestamps();

            // 같은 회원이 하루에 두 번 입장하지 않는다 (동시 요청을 막는 마지막 장치)
            $table->unique(['center_user_id', 'checked_in_on']);
            // 대시보드 일일 앱 출석 회원수 (03)
            $table->index(['center_id', 'checked_in_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('check_ins');
    }
};
