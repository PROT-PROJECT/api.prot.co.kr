<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * 수업일지에 붙인 외부 링크 (Figma 수정본 수업일지 · 외부 URL 미리보기 (선택) 1013:6052, 추가 PT 일지 링크 시트 1013:6127, 정해야할것 트레이너-19).
 * 일지마다 링크 하나다. 미리보기(제목, 출처, 대표 이미지)는 저장하지 않고 볼 때 링크 미리보기 API 가 주소를 읽어 만든다
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('lesson_journals', function (Blueprint $table) {
            $table->string('link_url', 2048)->nullable()->after('review');
        });
    }

    public function down(): void
    {
        Schema::table('lesson_journals', function (Blueprint $table) {
            $table->dropColumn('link_url');
        });
    }
};
