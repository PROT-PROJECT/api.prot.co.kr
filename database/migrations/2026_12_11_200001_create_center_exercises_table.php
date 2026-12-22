<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * 센터 보유 기구 (고객 요청 12-11, 정해야할것 09-A). 관리자가 등록한 운동 라이브러리(exercises)에서 센터마다 가진 운동을 고른 목록이다.
 * 트레이너앱 운동추가는 지금 센터의 이 목록만 보이고, 없는 운동은 트레이너가 기구 라이브러리에서 가져와 이 목록에 더한다 (그 센터 트레이너가 같이 쓴다).
 * 대표는 대표 웹 설정 보유 기구 탭에서 넣고 뺀다. 루틴, 수업일지 저장은 이 목록을 보지 않는다 (목록에서 뺀 운동을 쓰던 일지도 그대로 고칠 수 있다)
 * 지금 있는 센터는 그동안 운동추가에 라이브러리 전체가 보였으므로 지우지 않은 운동을 모두 넣어둔다. 지운 센터도 되살릴 수 있어 넣는다. 이 뒤로 만드는 센터는 빈 목록으로 시작한다
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('center_exercises', function (Blueprint $table) {
            $table->id();
            $table->foreignId('center_id')->constrained('centers')->cascadeOnDelete();
            $table->foreignId('exercise_id')->constrained('exercises')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['center_id', 'exercise_id']);
        });

        $now = now();
        $exerciseIds = DB::table('exercises')->whereNull('deleted_at')->orderBy('id')->pluck('id');

        DB::table('centers')->orderBy('id')->pluck('id')->each(
            fn ($centerId) => $exerciseIds->chunk(500)->each(fn ($exerciseIdChunk) => DB::table('center_exercises')->insert(
                $exerciseIdChunk->map(fn ($exerciseId) => [
                    'center_id' => $centerId,
                    'exercise_id' => $exerciseId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->values()->all()
            ))
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('center_exercises');
    }
};
