<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 본사 고객센터의 공식 문의 채널 설정 (보이는 대상마다 한 행). 읽고 쓰는 API 는 Spring 에만 있다
return new class extends Migration {
    public function up(): void
    {
        Schema::create('support_channels', function (Blueprint $table) {
            $table->id();
            $table->string('audience', 20)->unique();
            $table->tinyInteger('inquiry_enabled');
            $table->tinyInteger('phone_enabled');
            $table->tinyInteger('email_enabled');
            $table->string('department', 30);
            $table->unsignedBigInteger('admin_id');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('support_channels');
    }
};
