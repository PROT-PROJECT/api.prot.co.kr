<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 대표가 직접 탈퇴한 시각. 관리자가 지운 대표와 구분해 이 값이 있는 대표만 복구 기간 뒤에 개인정보를 지운다
        Schema::table('owners', function (Blueprint $table) {
            $table->string('contact', 20)->nullable()->change();
            $table->dateTime('withdrawn_at')->nullable();
            $table->dateTime('personal_info_erased_at')->nullable();
        });
    }

    public function down(): void
    {
        DB::table('owners')->whereNull('contact')->update(['contact' => '']);
        Schema::table('owners', function (Blueprint $table) {
            $table->string('contact', 20)->nullable(false)->change();
            $table->dropColumn(['withdrawn_at', 'personal_info_erased_at']);
        });
    }
};
