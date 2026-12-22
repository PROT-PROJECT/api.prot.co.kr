<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // 센터 대표 계정. 회원(users)과 테이블, 로그인 API(/api/owner/sign-in), 토큰(owner 가드)을 따로 쓴다 (App\Models\Owner)
        Schema::create('owners', function (Blueprint $table) {
            $table->id();
            $table->string('name', 50);
            // 대표자 휴대폰 (가입, 비밀번호 찾기 인증). 회원, 트레이너 계정과 같은 번호여도 된다 (휴대폰 중복은 이 표 안에서만 본다)
            $table->string('contact', 20);
            // 탈퇴한 계정의 이메일도 잡아 가입 때 막는다
            $table->string('email')->unique();
            $table->string('password');
            // 지금 보고 있는 지점. centers 보다 먼저 만들어져 외래 키 제약을 걸지 않는다
            $table->foreignId('center_id')->nullable();
            $table->dateTime('terms_agreed_at')->nullable();
            $table->softDeletes();
            $table->timestamps();

            $table->index('contact');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('owners');
    }
};
