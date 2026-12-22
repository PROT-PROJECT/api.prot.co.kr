<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        /*
         * 게시글 조회 기록. 대표 목록의 글별 조회수와 숫자 카드의 이번달 조회수, 전월 대비를 세려고 날짜가 있는 행으로 남긴다.
         * 같은 계정은 하루 한 번만 센다 (insertOrIgnore 로 넣어 동시에 들어와도 한 행이다). 대표, 관리자가 연 것은 세지 않는다
         */
        Schema::create('notice_views', function (Blueprint $table) {
            $table->id();
            $table->foreignId('notice_id')->constrained('notices');
            // 본 계정 (회원 user, 트레이너 trainer). 여러 계정 표를 가리켜 외래 키 제약을 걸지 않는다 (AppServiceProvider 의 morph 값)
            $table->string('account_type');
            $table->unsignedBigInteger('account_id');
            $table->date('viewed_on');

            $table->unique(['notice_id', 'account_type', 'account_id', 'viewed_on']);
            $table->index('viewed_on');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notice_views');
    }
};
