<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        /*
         * 08 수업일지. 수업 시작이 만들고, 상태 컬럼 없이 written_at 으로 작성 전과 작성을 나눈다.
         * 08 표는 09 루틴 표(routines, routine_exercises, routine_sets)를 가리켜 09 마이그레이션 뒤에 둔다 (SQLite 테스트 DB 는 만든 뒤의 외래 키를 걸지 않는다).
         * 다른 모델이 참조하지 않아 soft delete 를 두지 않는다. 관리자가 지우면 운동 행, 세트, 임시저장이 같이 지워진다
         */
        Schema::create('lesson_journals', function (Blueprint $table) {
            $table->id();
            // 수업 하나에 일지 하나. 시작 요청이 겹쳐도 하나만 생긴다
            $table->foreignId('lesson_id')->unique()->constrained('lessons');
            // 수업을 시작할 때 고른 회원 루틴. 관리자가 지운 루틴(soft delete)도 일지에서 보인다
            $table->foreignId('routine_id')->nullable()->constrained('routines')->nullOnDelete();
            // 시작할 때의 루틴 대상 부위 (BodyPart). 루틴을 나중에 고쳐도 지난 수업 부위가 바뀌지 않게 옮겨 둔다
            $table->string('body_part')->nullable();
            // 오늘 총평 (최대 300자). 작성완료 전에는 비어 있다
            $table->text('review')->nullable();
            // 처음 작성완료한 시각. 비어 있으면 작성 전이고 회원에게 보이지 않는다. 수정완료로 바뀌지 않는다
            $table->dateTime('written_at')->nullable();
            $table->timestamps();

            // 관리자 수업일지 목록, 03 대표 대시보드 방금 작성된 수업 일지
            $table->index('written_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lesson_journals');
    }
};
