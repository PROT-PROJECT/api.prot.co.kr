<?php

use App\Enums\CheckInMethod;
use App\Models\Center;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// 웹 브라우저 QR 체크인 (사용자 지시 11-30)
// centers.check_in_code: 센터 체크인 QR 코드에 담는 값. 대표 웹 설정에서 QR 을 보고 다시 발급한다
// check_ins.method: 입장 방식 (비콘, QR). 이미 있는 출석은 비콘 입장(비콘 테스트 줄 포함)이라 BEACON 으로 둔다
return new class extends Migration {
    public function up(): void
    {
        Schema::table('centers', function (Blueprint $table) {
            $table->string('check_in_code', Center::CHECK_IN_CODE_LENGTH)->nullable()->unique()->after('beacon_major');
        });

        // 이미 있는 센터(지운 센터 포함)에도 코드를 준다
        DB::table('centers')->whereNull('check_in_code')->orderBy('id')->pluck('id')->each(function (int $centerId) {
            DB::table('centers')->where('id', $centerId)->update(['check_in_code' => Center::generateCheckInCode()]);
        });

        Schema::table('check_ins', function (Blueprint $table) {
            $table->string('method')->default(CheckInMethod::BEACON)->after('center_user_id');
        });
    }

    public function down(): void
    {
        Schema::table('check_ins', function (Blueprint $table) {
            $table->dropColumn('method');
        });

        Schema::table('centers', function (Blueprint $table) {
            $table->dropUnique(['check_in_code']);
            $table->dropColumn('check_in_code');
        });
    }
};
