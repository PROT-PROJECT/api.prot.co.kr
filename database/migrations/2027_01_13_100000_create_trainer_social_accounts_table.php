<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // 트레이너의 카카오, Apple 로그인 연결. 로그인은 Spring 서버가 처리하고, 스키마만 여기서 만든다.
    // 한 사람이 회원이면서 트레이너일 수 있어 user_social_accounts 와 따로 둔다. provider_refresh_token 은 Apple 탈퇴 철회용 암호문이다
    public function up(): void
    {
        Schema::create('trainer_social_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('trainer_id')->constrained()->cascadeOnDelete();
            $table->string('provider', 20);
            $table->string('provider_user_id', 64);
            $table->text('provider_refresh_token')->nullable();
            $table->timestamps();
            $table->unique(['provider', 'provider_user_id']);
            $table->unique(['trainer_id', 'provider']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('trainer_social_accounts');
    }
};
