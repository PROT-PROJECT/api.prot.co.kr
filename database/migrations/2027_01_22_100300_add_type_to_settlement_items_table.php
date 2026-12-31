<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 마감한 때의 수업 유형(LESSON, LATE_CANCEL, NO_SHOW). 마감 뒤 회차를 복구해도 정산표의 줄은 그대로다. 비어 있으면 지금 수업 값으로 정한다
        Schema::table('settlement_items', function (Blueprint $table) {
            $table->string('type', 20)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('settlement_items', function (Blueprint $table) {
            $table->dropColumn('type');
        });
    }
};
