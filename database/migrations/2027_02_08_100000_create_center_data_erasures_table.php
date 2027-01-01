<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // 이용이 끝난 지점의 자료를 지운 기록 (Spring 정기 작업이 쓴다). 지운 건수만 남기고 지운 내용은 남기지 않는다
    public function up(): void
    {
        Schema::create('center_data_erasures', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('center_id')->index();
            $table->json('counts');
            $table->dateTime('erased_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('center_data_erasures');
    }
};
