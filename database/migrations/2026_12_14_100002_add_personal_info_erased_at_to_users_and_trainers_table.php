<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * 탈퇴하고 7일(계정 복구 기간)이 지난 회원, 트레이너 계정의 개인정보를 모두 지운 시각 (accounts:erase-withdrawn, 사용자 지시 12-14, 정해야할것 16-7).
 * 이때 연락처를 비울 수 있게 contact 를 nullable 로 바꾼다. 가입한 계정에는 항상 있고, 개인정보를 지운 탈퇴 계정만 비어 있다.
 * 비어 있는 탈퇴 계정만 매일 지우므로, 신고를 처리하지 않은 대화의 메시지가 남았거나 지우다 오류가 난 계정은 비워 두어 다음 날 다시 지운다
 */
return new class extends Migration {
    const TABLES = ['users', 'trainers'];

    public function up(): void
    {
        foreach (self::TABLES as $tableName) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->string('contact', 20)->nullable()->change();
                $table->dateTime('personal_info_erased_at')->nullable()->after('deleted_at');
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $tableName) {
            DB::table($tableName)->whereNull('contact')->update(['contact' => '']);
            Schema::table($tableName, function (Blueprint $table) {
                $table->string('contact', 20)->nullable(false)->change();
                $table->dropColumn('personal_info_erased_at');
            });
        }
    }
};
