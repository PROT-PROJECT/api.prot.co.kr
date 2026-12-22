<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        /*
         * 트레이너 리뷰(후기)와 답글. 수업 하나에 후기 하나다 (정해야할것 06-5).
         * soft delete 를 두지 않는다. 쓴 회원이나 관리자가 지우면 행을 지우고(신고 review_reports 도 같이 지운다) 그 수업은 다시 후기를 받을 수 있다
         */
        Schema::create('reviews', function (Blueprint $table) {
            $table->id();
            // 센터, 쓴 회원(명부 행), 받은 트레이너는 후기를 쓴 수업 값이다
            $table->foreignId('center_id')->constrained('centers');
            $table->foreignId('center_user_id')->constrained('center_users');
            $table->foreignId('trainer_id')->constrained('trainers');
            $table->foreignId('lesson_id')->unique()->constrained('lessons');
            // 후기 글 (최대 500자)
            $table->text('content');
            // 별점 1 ~ 5, ReviewTag 값 배열. 후기 입력칸에 고르는 칸이 없어 비어 있어도 된다 (정해야할것 06-6)
            $table->unsignedTinyInteger('rating')->nullable();
            $table->json('tags')->nullable();
            // 트레이너 답글 (최대 500자)과 답글을 단 시각
            $table->text('reply')->nullable();
            $table->dateTime('replied_at')->nullable();
            // 나만 보기. 1 이면 회원 쪽 목록, 리뷰 수, 평점에서 빠진다 (정해야할것 06-7)
            $table->boolean('is_private')->default(false);
            $table->timestamps();

            $table->index(['trainer_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reviews');
    }
};
