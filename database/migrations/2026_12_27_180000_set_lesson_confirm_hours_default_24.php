<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('centers', function (Blueprint $table) {
            $table->unsignedInteger('lesson_confirm_hours')->default(24)->change();
        });

        // 운영에 나가기 전이라 48 은 옛 기본값이 들어간 행이다
        DB::table('centers')->where('lesson_confirm_hours', 48)->update(['lesson_confirm_hours' => 24]);
    }

    public function down(): void
    {
        Schema::table('centers', function (Blueprint $table) {
            $table->unsignedInteger('lesson_confirm_hours')->default(48)->change();
        });
    }
};
