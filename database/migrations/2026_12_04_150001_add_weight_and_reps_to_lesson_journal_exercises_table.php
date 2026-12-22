<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * 트레이너가 수업일지 작성, 수정에서 고친 운동별 대표 무게와 횟수 (Figma 수정본 수업일지 · 작성 1:12240, 수정 1:12160 의 운동 기록 · 무게 및 횟수 조절 986:20530).
 * 비어 있으면 지금처럼 기록한 세트 가운데 가장 무거운 세트가 대표 기록이다. 수업 중 기록한 세트(lesson_journal_sets)는 바꾸지 않는다
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('lesson_journal_exercises', function (Blueprint $table) {
            // 무게 kg (0 은 맨몸, 0.1kg 단위까지), 횟수. 둘은 같이 채운다
            $table->decimal('weight', 5, 1)->nullable()->after('comment');
            $table->unsignedInteger('reps')->nullable()->after('weight');
        });
    }

    public function down(): void
    {
        Schema::table('lesson_journal_exercises', function (Blueprint $table) {
            $table->dropColumn(['weight', 'reps']);
        });
    }
};
