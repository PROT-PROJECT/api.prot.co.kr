<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('centers', function (Blueprint $table) {
            // 출석 1회로 회원에게 주는 포인트. 센터가 정하고, 기본은 지금까지 주던 100
            $table->unsignedInteger('check_in_point')->default(100);
        });
    }

    public function down(): void
    {
        Schema::table('centers', function (Blueprint $table) {
            $table->dropColumn('check_in_point');
        });
    }
};
