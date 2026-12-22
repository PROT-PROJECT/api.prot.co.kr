<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // 트레이너 계정. 회원(users)과 테이블, 로그인 API(/api/trainer/sign-in), 토큰(trainer 가드)을 따로 쓴다 (App\Models\Trainer)
        Schema::create('trainers', function (Blueprint $table) {
            $table->id();
            $table->string('name', 50);
            // 휴대폰으로 로그인해 비밀번호가 없다. 회원 계정과 같은 번호여도 된다 (휴대폰 중복은 이 표 안에서만 본다)
            $table->string('contact', 20);
            // 프로필 편집에서 고칠 수 없는 값이라 가입 때 받는다
            $table->string('gender');
            $table->string('trainer_code', 5)->unique();
            // 지금 센터 (소속 센터 시트에서 고른 센터). centers 보다 먼저 만들어져 외래 키 제약을 걸지 않는다
            $table->foreignId('center_id')->nullable();
            $table->dateTime('terms_agreed_at')->nullable();
            $table->dateTime('marketing_agreed_at')->nullable();
            $table->softDeletes();
            $table->timestamps();

            $table->index('contact');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('trainers');
    }
};
