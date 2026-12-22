<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // 회원이 루틴을 따라 한 운동 기록. 상태 컬럼 없이 ended_at 이 비어 있으면 진행 중이다
        Schema::create('workouts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('center_id')->constrained('centers');
            $table->foreignId('center_user_id')->constrained('center_users');
            $table->foreignId('routine_id')->constrained('routines');
            $table->dateTime('started_at');
            // 루틴의 모든 세트를 마쳤거나 회원이 [운동 종료] 로 끝낸 시각
            $table->dateTime('ended_at')->nullable();
            // 일시정지한 시각. 멈춘 동안만 채운다 (정해야할것 09-G)
            $table->dateTime('paused_at')->nullable();
            // 지금까지 멈춘 시간의 합(초). 운동 시간은 시작부터 끝까지에서 이 값과 지금 멈춘 시간을 뺀다
            $table->unsignedInteger('paused_seconds')->default(0);
            $table->timestamps();

            // 같은 날 같은 루틴의 진행 중 운동 찾기
            $table->index(['center_user_id', 'routine_id', 'started_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workouts');
    }
};
