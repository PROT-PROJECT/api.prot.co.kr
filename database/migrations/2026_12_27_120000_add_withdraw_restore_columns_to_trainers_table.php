<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('trainers', function (Blueprint $table) {
            $table->string('withdraw_reason')->nullable();
            $table->dateTime('restored_at')->nullable()->comment('이 시각 전에 발급한 토큰은 받지 않는다');
        });
    }

    public function down(): void
    {
        Schema::table('trainers', function (Blueprint $table) {
            $table->dropColumn(['withdraw_reason', 'restored_at']);
        });
    }
};
