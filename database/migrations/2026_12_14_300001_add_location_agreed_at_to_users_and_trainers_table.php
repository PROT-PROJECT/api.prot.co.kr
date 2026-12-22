<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 회원, 트레이너가 위치기반서비스 이용약관에 동의한 시각. 비어 있으면 앱이 기기 위치를 쓰지 않는다 (앱에서 위치를 처음 쓸 때 동의를 받는다)
return new class extends Migration {
    const TABLES = ['users', 'trainers'];

    public function up(): void
    {
        foreach (self::TABLES as $tableName) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->dateTime('location_agreed_at')->nullable()->after('marketing_agreed_at');
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $tableName) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->dropColumn('location_agreed_at');
            });
        }
    }
};
