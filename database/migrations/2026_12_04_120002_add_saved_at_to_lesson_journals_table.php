<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * 트레이너가 수업일지를 저장한 시각 (Figma 수정본 지난 수업 기록 1005:7936 "이 일지는 저장한 뒤 회원에게 따로 보낼 수 있어요.").
 * 지난 수업 기록은 저장만 하고 회원에게 보내기(written_at, 수업일지 도착 카드와 알림)는 따로 한다. 회원에게 보이는 것은 지금처럼 written_at 이 있는 일지다.
 * 수업 진행 뒤 작성완료는 저장과 보내기를 한 번에 해서 두 시각이 같다. 이미 작성완료한 일지는 written_at 으로 채운다
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('lesson_journals', function (Blueprint $table) {
            $table->dateTime('saved_at')->nullable()->after('review');
        });

        DB::table('lesson_journals')->whereNotNull('written_at')->update(['saved_at' => DB::raw('written_at')]);
    }

    public function down(): void
    {
        Schema::table('lesson_journals', function (Blueprint $table) {
            $table->dropColumn('saved_at');
        });
    }
};
