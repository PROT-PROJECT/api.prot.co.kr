<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        /*
         * 대화방. 같은 조합(center_id, type, center_user_id, trainer_id)은 한 행이다.
         * 조합에 nullable 칸이 있어 unique 제약으로 막을 수 없어 Conversation::open 이 센터 행 잠금 뒤 찾고 만든다.
         * 마지막 메시지 시각과 읽지 않은 수는 메시지로 센다. 지우는 화면이 없어 soft delete 를 두지 않는다
         */
        Schema::create('conversations', function (Blueprint $table) {
            $table->id();
            // 대표 쪽은 이 센터의 대표다
            $table->foreignId('center_id')->constrained('centers');
            $table->string('type');
            // 회원 명부 행 (USER_TRAINER, OWNER_USER), 트레이너 (USER_TRAINER, OWNER_TRAINER). 외래 키가 각 칸의 index 를 만든다
            $table->foreignId('center_user_id')->nullable()->constrained('center_users');
            $table->foreignId('trainer_id')->nullable()->constrained('trainers');
            $table->timestamps();

            $table->index(['center_id', 'type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('conversations');
    }
};
