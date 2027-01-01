<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // 루틴, 수업일지, 운동 기록은 운동 이름을 따로 두지 않고 exercises.name 을 읽는다
    private const RECORDS = ['routine_exercises', 'lesson_journal_exercises', 'workout_sets'];

    public function up(): void
    {
        // 센터가 보유 기구에 따로 붙인 이름. 비어 있으면 공용 운동 이름을 쓴다 (Spring)
        // 칸 이름이 name 이면 exercises 와 조인하는 쿼리의 name 이 모호해져서 custom_name 이다
        Schema::table('center_exercises', function (Blueprint $table) {
            $table->string('custom_name', 50)->nullable();
        });

        // 기록을 저장할 때의 지점 이름. 비어 있으면 공용 이름을 쓴다. 지점 이름을 나중에 바꿔도 저장된 기록은 그대로다
        foreach (self::RECORDS as $records) {
            Schema::table($records, function (Blueprint $table) {
                $table->string('exercise_name', 50)->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::table('center_exercises', function (Blueprint $table) {
            $table->dropColumn('custom_name');
        });

        foreach (self::RECORDS as $records) {
            Schema::table($records, function (Blueprint $table) {
                $table->dropColumn('exercise_name');
            });
        }
    }
};
