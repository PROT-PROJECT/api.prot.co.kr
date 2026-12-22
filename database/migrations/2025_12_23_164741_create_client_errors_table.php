<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('client_errors', function (Blueprint $table) {
            $table->id();
            // 오류를 보낸 계정 (회원 user, 트레이너 trainer, 대표 owner, 관리자 admin). 로그인하지 않았으면 비운다
            $table->nullableMorphs('account');
            $table->string('ip')->nullable();
            $table->string('url')->nullable();
            $table->string('message')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('client_errors');
    }
};
