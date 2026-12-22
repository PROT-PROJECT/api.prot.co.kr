<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * 트레이너도 받은 리뷰를 신고한다 (트레이너앱 리뷰 카드 점 세 개 메뉴의 신고하기, 사용자 지시 12-02 Apple 1.2 심사 대응).
 * 회원 신고와 같은 표에 두고 신고한 사람 칸을 회원(user_id)과 트레이너(trainer_id)로 나눈다. 한 행은 둘 중 하나만 채운다.
 * 같은 표라 관리자 리뷰 목록의 신고 수, 신고 거르기, 신고 수 정렬(withCount reports)이 회원 신고와 트레이너 신고를 같이 센다.
 * 한 트레이너가 같은 리뷰를 한 번만 신고하게 unique (review_id, trainer_id) 를 둔다. 회원 행은 trainer_id 가, 트레이너 행은 user_id 가 비어 있어
 * 두 unique 가 서로의 행을 막지 않는다 (MySQL, SQLite 모두 unique 에서 NULL 끼리는 같은 값으로 보지 않는다)
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('review_reports', function (Blueprint $table) {
            $table->foreignId('user_id')->nullable()->change();
        });

        Schema::table('review_reports', function (Blueprint $table) {
            $table->foreignId('trainer_id')->nullable()->after('user_id')->constrained('trainers');

            $table->unique(['review_id', 'trainer_id']);
        });
    }

    // 되돌리면 트레이너 신고 행은 신고한 회원이 없어 지운다
    public function down(): void
    {
        Schema::table('review_reports', function (Blueprint $table) {
            $table->dropUnique(['review_id', 'trainer_id']);
            $table->dropConstrainedForeignId('trainer_id');
        });

        DB::table('review_reports')->whereNull('user_id')->delete();

        Schema::table('review_reports', function (Blueprint $table) {
            $table->foreignId('user_id')->nullable(false)->change();
        });
    }
};
