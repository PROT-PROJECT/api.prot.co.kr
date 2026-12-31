<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 트레이너 초대 코드를 헬스장 코드(centers.code)와 따로 둔다. 새로 발급하면 이전 코드는 만료 안내만 하려고 남긴다
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('centers', function (Blueprint $table) {
            $table->string('trainer_invite_code', 5)->nullable()->unique()->after('code');
            $table->string('trainer_invite_previous_code', 5)->nullable()->after('trainer_invite_code');
        });
    }

    public function down(): void
    {
        Schema::table('centers', function (Blueprint $table) {
            $table->dropUnique(['trainer_invite_code']);
            $table->dropColumn(['trainer_invite_code', 'trainer_invite_previous_code']);
        });
    }
};
