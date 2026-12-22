<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        /*
         * 회원이 트레이너를 차단한 행. 켜고 끄는 사용자별 상태라 해제하면 행을 지운다.
         * 채팅 설정이 마이(계정) 아래라 명부 행이 아니라 계정으로 둔다
         */
        Schema::create('blocks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users');
            $table->foreignId('trainer_id')->constrained('trainers');
            $table->timestamps();

            $table->unique(['user_id', 'trainer_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('blocks');
    }
};
