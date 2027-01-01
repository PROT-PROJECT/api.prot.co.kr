<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 센터 공통 PT 상품의 1회 수업 시간(분). 예전에 만든 상품은 비어 있고 대표가 고칠 때 채운다
        Schema::table('center_pt_products', function (Blueprint $table) {
            $table->unsignedSmallInteger('lesson_minutes')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('center_pt_products', function (Blueprint $table) {
            $table->dropColumn('lesson_minutes');
        });
    }
};
