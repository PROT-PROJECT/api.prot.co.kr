<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // 수업일지 임시저장. 지우는 화면이 없어 계속 쌓고, 작성완료 뒤에도 남겨 수정 화면에서 불러온다 (정해야할것 08-F)
        Schema::create('lesson_journal_drafts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lesson_journal_id')->constrained('lesson_journals')->cascadeOnDelete();
            // 저장할 때의 작성 칸 값 {review, exercises: [{id, comment}]}. exercises.id 는 수업일지 운동 행 id 다
            $table->json('content');
            $table->timestamps();

            $table->index(['lesson_journal_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lesson_journal_drafts');
    }
};
