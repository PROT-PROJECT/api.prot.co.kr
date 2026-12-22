<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // 트레이너 자격증. 다른 모델이 참조하지 않아 지우면 행을 지운다
        Schema::create('trainer_certificates', function (Blueprint $table) {
            $table->id();
            // 프로필별 조회는 외래 키 인덱스(MySQL 이 만든다)를 쓴다
            $table->foreignId('trainer_profile_id')->constrained('trainer_profiles')->cascadeOnDelete();
            $table->string('name', 50);
            // 발행처, 발행기관
            $table->string('issuer', 50);
            $table->unsignedSmallInteger('acquired_year');
            // 관리자가 인증한 시각. 트레이너가 이름, 발행처, 취득연도를 바꾸면 비운다 (정해야할것 06-8)
            $table->dateTime('verified_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('trainer_certificates');
    }
};
