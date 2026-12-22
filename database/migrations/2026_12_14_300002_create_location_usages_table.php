<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 위치정보 이용 사실 확인자료 (위치정보법 제16조 제2항). 누가 언제 어떤 기능에 위치를 썼는지만 남기고 좌표는 남기지 않는다
return new class extends Migration {
    public function up(): void
    {
        Schema::create('location_usages', function (Blueprint $table) {
            $table->id();
            $table->morphs('account');
            $table->string('type')->comment('LocationUsageType');
            $table->timestamps();

            // 보관 기간이 지난 행을 지울 때 찾는다
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('location_usages');
    }
};
