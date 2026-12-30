<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('center_exercises', function (Blueprint $table) {
            // 센터가 가진 기구의 수량. 이미 담아 둔 기구는 1대로 본다
            $table->unsignedSmallInteger('quantity')->default(1);
        });
    }

    public function down(): void
    {
        Schema::table('center_exercises', function (Blueprint $table) {
            $table->dropColumn('quantity');
        });
    }
};
