<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // 카카오, Apple 이 확인해 준 이메일. Spring 이 로그인 때 채우고, 다른 방법으로 로그인한 같은 사람을 찾는 데 쓴다.
    // 두 연결(카카오, Apple)이 같은 값을 가지므로 unique 가 아니다. 연결 행을 지우면 같이 지워진다
    public function up(): void
    {
        Schema::table('user_social_accounts', function (Blueprint $table) {
            $table->string('email')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('user_social_accounts', function (Blueprint $table) {
            $table->dropIndex(['email']);
            $table->dropColumn('email');
        });
    }
};
