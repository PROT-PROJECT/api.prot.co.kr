<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // 로그인 방법을 해제한 적이 있는 회원. 해제한 방법이 이메일로 다시 붙지 않게 연결 행과 따로 남긴다 (Spring 이 읽고 쓴다).
    // 외래키를 두지 않는다: users 를 가리키는 표에 행이 있으면 Spring 의 계정 합치기가 이용 기록이 있는 계정으로 본다
    public function up()
    {
        Schema::create('user_social_unlinks', function (Blueprint $table) {
            $table->unsignedBigInteger('user_id')->primary();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down()
    {
        Schema::dropIfExists('user_social_unlinks');
    }
};
