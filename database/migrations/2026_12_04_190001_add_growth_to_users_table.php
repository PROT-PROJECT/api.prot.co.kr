<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Figma 수정본 회원 성장 (홈 출석과 칭호 요약 1030:3715, 나의 성장 1030:3214, 칭호 보관함 1030:3289, 마이 1005:7382).
 * 누적 경험치(xp)와 누적 출석일(attendance_count)은 출석 기록에서 다시 셀 수 있지만, 칭호를 얻은 회원 수('128명의 회원만이 얻었어요')를 세려고 회원 행에 남긴다.
 * 출석이 생기거나 바뀔 때 User::refreshGrowth 가 다시 센다. 대표 칭호(representative_title)는 회원이 칭호 보관함에서 고른 MemberTitle 이고, 고르지 않았으면 비어 있다
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->unsignedInteger('xp')->default(0);
            $table->unsignedInteger('attendance_count')->default(0);
            $table->string('representative_title')->nullable();
            $table->index('xp');
            $table->index('attendance_count');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['xp']);
            $table->dropIndex(['attendance_count']);
            $table->dropColumn(['xp', 'attendance_count', 'representative_title']);
        });
    }
};
