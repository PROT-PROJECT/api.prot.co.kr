<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Figma 수정본 회원 운동 흐름 (홈 [운동 시작] -> 운동 시작! 모달 -> 나의 운동 860:17069 -> [운동 종료] -> 운동 기록 860:17030).
 * [운동 시작]은 루틴 없이 운동 시간을 재기 시작해서 routine_id 를 비울 수 있게 한다. 나의 운동에서 루틴을 시작하면 그 운동에 루틴이 붙는다.
 * 운동을 끝낼 때 고른 운동 부위, 유형(WorkoutType 목록)을 types 에 남긴다. 체크인 최근 출석이 그날 운동의 부위와 운동 시간을 보여 준다
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('workouts', function (Blueprint $table) {
            $table->foreignId('routine_id')->nullable()->change();
            $table->json('types')->nullable()->after('paused_seconds');
        });
    }

    // 되돌리면 루틴 없이 시작한 운동은 루틴 칸을 채울 수 없어 지운다
    public function down(): void
    {
        Schema::table('workouts', function (Blueprint $table) {
            $table->dropColumn('types');
        });

        DB::table('workout_sets')->whereIn('workout_id', DB::table('workouts')->whereNull('routine_id')->select('id'))->delete();
        DB::table('workouts')->whereNull('routine_id')->delete();

        Schema::table('workouts', function (Blueprint $table) {
            $table->foreignId('routine_id')->nullable(false)->change();
        });
    }
};
