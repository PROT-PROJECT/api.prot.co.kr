<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        /*
         * 회원 문의와 대표 답변 (14). 답변 상태(InquiryStatus)는 컬럼으로 두지 않고 answered_at 으로 계산한다.
         * 다른 모델이 참조하지 않고 회원, 대표가 지우는 화면이 없어 soft delete 를 쓰지 않는다 (관리자 삭제만 행을 지운다).
         * 회원 계정은 명부 행의 user_id 로 찾아 user_id 칸을 두지 않는다
         */
        Schema::create('inquiries', function (Blueprint $table) {
            $table->id();
            // 문의를 받는 센터 (헬스장변경 시트에서 고른 센터). 회원이 지금 센터를 바꿔도 바뀌지 않는다
            $table->foreignId('center_id')->constrained('centers');
            // 문의한 회원의 그 센터 명부 행
            $table->foreignId('center_user_id')->constrained('center_users');
            // 문의 유형 InquiryType
            $table->string('type');
            // 제목 (최대 50자)
            $table->string('title');
            // 내용 (최대 1000자)
            $table->text('description');
            // 익명으로 접수. 대표 응답에는 문의한 회원을 싣지 않는다 (정해야할것 14-B)
            $table->boolean('is_anonymous')->default(false);
            // 대표 답변 (최대 1000자)과 답변 시각. 답변 시각이 비어 있으면 미응답이다
            $table->text('answer')->nullable();
            $table->dateTime('answered_at')->nullable();
            $table->timestamps();

            $table->index(['center_id', 'answered_at']);
            $table->index(['center_user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inquiries');
    }
};
