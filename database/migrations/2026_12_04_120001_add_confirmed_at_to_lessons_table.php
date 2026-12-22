<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * 트레이너앱 지난 수업 기록 (Figma 수정본 1005:7633, 1005:21055). 예약 시간이 끝나도록 앱에서 시작하지 않은 수업을 트레이너가 실제로 진행했다고 확인한 시각이다.
 * 확인하면 수업이 완료되고 실제 수업 시간은 started_at, ended_at 에 둔다. 비어 있으면 앱에서 시작하고 끝낸 수업(또는 아직 끝나지 않은 수업)이다
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('lessons', function (Blueprint $table) {
            $table->dateTime('confirmed_at')->nullable()->after('ended_at');
        });
    }

    public function down(): void
    {
        Schema::table('lessons', function (Blueprint $table) {
            $table->dropColumn('confirmed_at');
        });
    }
};
