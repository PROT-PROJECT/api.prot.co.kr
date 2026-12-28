<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Apple 탈퇴 때 토큰을 철회하려고 Spring 서버가 암호문으로 저장한다
    public function up(): void
    {
        Schema::table('user_social_accounts', function (Blueprint $table) {
            $table->text('provider_refresh_token')->nullable()->after('provider_user_id');
        });
    }

    public function down(): void
    {
        Schema::table('user_social_accounts', function (Blueprint $table) {
            $table->dropColumn('provider_refresh_token');
        });
    }
};
