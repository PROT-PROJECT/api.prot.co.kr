<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 센터가 보유 기구에 따로 정한 분류. 비어 있으면 공용 운동 목록의 분류를 쓴다 (Spring)
        Schema::table('center_exercises', function (Blueprint $table) {
            $table->string('part')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('center_exercises', function (Blueprint $table) {
            $table->dropColumn('part');
        });
    }
};
