<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        /*
         * 회원이 다른 회원의 리뷰를 신고한 기록 (리뷰 카드 점 세 개 메뉴의 신고하기, 정해야할것 확정된 것 회원-1 일부).
         * 앱 스토어 심사가 사용자 작성 콘텐츠에 신고 기능을 요구해서 둔다. 관리자 리뷰 목록이 신고 수로 거르고, 리뷰를 비공개로 바꾸거나 지운다.
         * 리뷰를 지우면(회원 본인, 관리자) 신고 기록도 같이 지운다
         */
        Schema::create('review_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('review_id')->constrained('reviews')->cascadeOnDelete();
            // 신고한 회원 계정. 한 회원이 같은 리뷰를 한 번만 신고한다
            $table->foreignId('user_id')->constrained('users');
            $table->timestamps();

            $table->unique(['review_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('review_reports');
    }
};
