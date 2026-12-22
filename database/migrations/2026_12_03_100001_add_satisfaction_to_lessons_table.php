<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * 트레이너 리뷰를 수업 만족도로 바꾼다 (Figma 수정본 확정 12-03. 트레이너앱 메모 "트레이너리뷰 삭제 → 몇명이 만족했어요 level로 조정").
 * 회원은 끝난 수업마다 좋아요, 아쉬워요 중 하나로 응답하고(lessons.satisfaction), 트레이너 프로필에는 좋아요를 고른 회원 수만 보인다.
 * 트레이너앱 마이의 회원 만족도 "신규 N" 은 트레이너가 회원 만족도 화면을 마지막으로 연 시각(trainer_profiles.satisfaction_checked_at) 뒤의 좋아요 수다.
 * 수업 종료 메시지는 후기 요청(REVIEW_REQUEST) 대신 PT 수업 종료(LESSON_ENDED) 카드가 되어 이미 보낸 메시지의 종류도 바꾼다
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('lessons', function (Blueprint $table) {
            $table->string('satisfaction')->nullable()->after('ended_at');
            $table->dateTime('satisfaction_responded_at')->nullable()->after('satisfaction');
        });

        Schema::table('trainer_profiles', function (Blueprint $table) {
            $table->dateTime('satisfaction_checked_at')->nullable();
        });

        DB::table('messages')->where('type', 'REVIEW_REQUEST')->update(['type' => 'LESSON_ENDED']);
    }

    // 되돌리면 수업일지 도착(JOURNAL_ARRIVED) 메시지는 예전 종류에 없어 지운다
    public function down(): void
    {
        DB::table('messages')->where('type', 'JOURNAL_ARRIVED')->delete();
        DB::table('messages')->where('type', 'LESSON_ENDED')->update(['type' => 'REVIEW_REQUEST']);

        Schema::table('trainer_profiles', function (Blueprint $table) {
            $table->dropColumn('satisfaction_checked_at');
        });

        Schema::table('lessons', function (Blueprint $table) {
            $table->dropColumn(['satisfaction', 'satisfaction_responded_at']);
        });
    }
};
