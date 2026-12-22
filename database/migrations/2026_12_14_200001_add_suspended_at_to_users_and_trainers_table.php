<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 관리자가 회원, 트레이너 계정의 이용을 정지한 시각 (사용자 지시 12-14, 정해야할것 관리자-6). 비어 있으면 정지하지 않은 계정이다 (SuspendsAccount)
return new class extends Migration {
    const TABLES = ['users', 'trainers'];

    public function up(): void
    {
        foreach (self::TABLES as $tableName) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->dateTime('suspended_at')->nullable()->after('deleted_at');
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $tableName) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->dropColumn('suspended_at');
            });
        }
    }
};
