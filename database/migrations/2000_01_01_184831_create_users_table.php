<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // 회원 계정. 트레이너는 trainers, 대표는 owners, 관리자는 admins 에 따로 있다
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name', 50);
            $table->string('nickname', 20)->nullable();
            // 회원이 닉네임을 다른 값으로 바꾼 마지막 시각 (기록용, 수정 주기 제한은 없다. 확정된 것 정책-2). 처음 정하기(비어 있던 닉네임)와 관리자 수정은 남기지 않는다
            $table->dateTime('nickname_changed_at')->nullable();
            // 휴대폰으로 로그인해 비밀번호가 없다. 트레이너, 대표 계정과 같은 번호여도 된다 (휴대폰 중복은 이 표 안에서만 본다)
            $table->string('contact', 20);
            // 지금 센터. centers 보다 먼저 만들어져 외래 키 제약을 걸지 않는다
            $table->foreignId('center_id')->nullable();
            $table->dateTime('terms_agreed_at')->nullable();
            $table->dateTime('marketing_agreed_at')->nullable();
            $table->string('withdraw_reason')->nullable();
            $table->softDeletes();
            $table->timestamps();

            $table->index('center_id');
            $table->index('contact');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('users');
    }
};
