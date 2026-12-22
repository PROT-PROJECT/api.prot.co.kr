<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // 한 사람이 기기를 여럿 쓰고, 한 기기(토큰)는 마지막으로 로그인한 계정 하나에만 붙는다 (정해야할것 15-F8)
        Schema::create('push_tokens', function (Blueprint $table) {
            $table->id();
            // 이 기기로 로그인한 계정 (회원 user, 트레이너 trainer). 여러 계정 표를 가리켜 외래 키 제약을 걸지 않는다
            $table->string('account_type');
            $table->unsignedBigInteger('account_id');
            $table->string('token')->unique();
            $table->timestamps();

            $table->index(['account_type', 'account_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('push_tokens');
    }
};
