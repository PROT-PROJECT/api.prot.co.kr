<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // 트레이너마다 한 행. 트레이너 계정을 만들 때 빈 행으로 같이 만들고 지우지 않는다
        Schema::create('trainer_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('trainer_id')->unique()->constrained('trainers');
            // 트레이너를 시작한 해. 화면은 년차(올해 - 시작한 해 + 1)로 주고받는다 (정해야할것 06-2)
            $table->unsignedSmallInteger('career_started_year')->nullable();
            // 전문분야 TrainerSpecialty 값 배열
            $table->json('specialties')->nullable();
            // 소개 (최대 200자)
            $table->text('introduction')->nullable();
            $table->string('one_line_introduction', 80)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('trainer_profiles');
    }
};
