<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 관리자가 비공개한 후기. 공개 여부는 계속 is_private 가 정하고, 이 칸이 켜져 있으면 트레이너가 다시 공개할 수 없다. 이 칸이 생기기 전에 관리자가 숨긴 후기는 가릴 수 없어 0 이다
return new class extends Migration {
    public function up(): void
    {
        Schema::table('reviews', function (Blueprint $table) {
            $table->boolean('hidden_by_admin')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('reviews', function (Blueprint $table) {
            $table->dropColumn('hidden_by_admin');
        });
    }
};
