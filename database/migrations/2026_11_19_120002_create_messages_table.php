<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // 메시지. 사진(photo_img), 첨부 파일(attachment_file)은 media 표에 둔다. 지우는 화면이 없어 soft delete 를 두지 않는다
        Schema::create('messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->constrained('conversations');
            // 보낸 사람 (회원 user, 트레이너 trainer, 대표 owner). 후기 요청은 수업 트레이너다. 여러 계정 표를 가리켜 외래 키 제약을 걸지 않는다
            $table->string('sender_type');
            $table->unsignedBigInteger('sender_id');
            $table->string('type');
            // 글 (TEXT 에만, 최대 1000자)
            $table->text('body')->nullable();
            // 후기를 요청한 수업 (REVIEW_REQUEST)
            $table->foreignId('lesson_id')->nullable()->constrained('lessons');
            // 상대가 읽은 시각. 대화는 두 쪽뿐이라 메시지마다 한 칸이면 된다
            $table->dateTime('read_at')->nullable();
            $table->timestamps();

            $table->index(['conversation_id', 'id']);
            $table->index(['conversation_id', 'read_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('messages');
    }
};
