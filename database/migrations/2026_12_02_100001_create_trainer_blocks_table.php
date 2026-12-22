<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        /*
         * 트레이너가 회원을 차단한 행 (트레이너앱 대화 머리줄의 차단, 사용자 지시 12-02 Apple 1.2 심사 대응, 정해야할것 12-D).
         * 회원이 트레이너를 차단한 blocks 와 같은 모양이고, 켜고 끄는 사용자별 상태라 해제하면 행을 지운다.
         * 회원이 한 차단(blocks.user_id)과 같이 명부 행이 아니라 회원 계정으로 둔다. 같은 회원이 다른 센터 명부에 있어도 그 회원과의 대화가 모두 막힌다
         */
        Schema::create('trainer_blocks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('trainer_id')->constrained('trainers');
            $table->foreignId('user_id')->constrained('users');
            $table->timestamps();

            $table->unique(['trainer_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('trainer_blocks');
    }
};
