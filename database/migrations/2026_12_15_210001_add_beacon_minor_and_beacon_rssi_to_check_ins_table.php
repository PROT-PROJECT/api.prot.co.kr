<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// check_ins.beacon_minor, beacon_rssi: 비콘 체크인에서 감지한 비콘의 minor 와 신호 세기(dBm) (사용자 지시 12-15)
// 어느 비콘에 얼마나 가까이서 잡혔는지 알아보려고 남긴다 (멀리서 체크인됐다는 문의 확인, 신호 세기 기준을 다시 정할 때). 체크인 판단에는 쓰지 않는다
// QR 체크인과 이 값을 보내기 전 앱 화면이 보낸 비콘 체크인은 null 이다
return new class extends Migration {
    public function up(): void
    {
        Schema::table('check_ins', function (Blueprint $table) {
            $table->unsignedSmallInteger('beacon_minor')->nullable()->after('method');
            $table->smallInteger('beacon_rssi')->nullable()->after('beacon_minor');
        });
    }

    public function down(): void
    {
        Schema::table('check_ins', function (Blueprint $table) {
            $table->dropColumn(['beacon_minor', 'beacon_rssi']);
        });
    }
};
