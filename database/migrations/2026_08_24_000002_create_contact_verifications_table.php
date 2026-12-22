<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('contact_verifications', function (Blueprint $table) {
            $table->id();
            $table->string('contact');
            // 인증을 쓸 계정 표 (회원앱 user, 트레이너앱 trainer, 대표 웹 owner). 같은 번호로 회원, 트레이너, 대표 계정을 따로 가질 수 있어 앱끼리 인증이 섞이지 않게 나눈다
            $table->string('account_type');
            $table->string('code');
            $table->string('ip')->nullable();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->dateTime('expires_at')->nullable();
            $table->dateTime('verified_at')->nullable();
            $table->timestamps();

            // updateOrCreate 동시 요청에도 연락처와 계정 표마다 한 행만 남게 한다
            $table->unique(['contact', 'account_type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contact_verifications');
    }
};
