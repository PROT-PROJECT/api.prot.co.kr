<?php

use App\Models\CheckIn;
use Carbon\Carbon;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// check_ins.is_auto_checked_out: 자동 퇴장인지 (사용자 결정 12-10). check-ins:close-open 이 입장 6시간 뒤 채운 퇴장이면 1, 관리자가 넣거나 고친 퇴장이면 0 이다
// 자동 퇴장 시각은 실제로 나간 시각이 아니라서 회원앱 최근 출석과 관리자 체크인 목록이 퇴장 시각과 머문 시간을 보여주지 않는다
// 이미 명령이 채운 출석(퇴장 시각이 입장 시각 + 6시간과 초까지 같은 출석)도 1 로 둔다
return new class extends Migration {
    // 명령은 12-09 에 처음 배포했고 퇴장을 채울 때 updated_at 도 바뀐다. 그 전에 관리자가 넣은 6시간짜리 퇴장까지 바꾸지 않게 그날 뒤에 바뀐 행만 본다
    private const AUTO_CHECK_OUT_RELEASED_AT = '2026-12-09 00:00:00';

    public function up(): void
    {
        Schema::table('check_ins', function (Blueprint $table) {
            $table->boolean('is_auto_checked_out')->default(false)->after('checked_out_at');
        });

        DB::table('check_ins')
            ->whereNotNull('checked_out_at')
            ->where('updated_at', '>=', self::AUTO_CHECK_OUT_RELEASED_AT)
            ->select(['id', 'checked_in_at', 'checked_out_at'])
            ->chunkById(1000, function (Collection $checkIns) {
                $autoCheckedOutIds = $checkIns
                    ->filter(fn (object $checkIn) => Carbon::parse($checkIn->checked_in_at)->addHours(CheckIn::AUTO_CHECK_OUT_HOURS)->equalTo(Carbon::parse($checkIn->checked_out_at)))
                    ->pluck('id');

                if ($autoCheckedOutIds->isNotEmpty()) {
                    DB::table('check_ins')->whereIn('id', $autoCheckedOutIds)->update(['is_auto_checked_out' => 1]);
                }
            });
    }

    public function down(): void
    {
        Schema::table('check_ins', function (Blueprint $table) {
            $table->dropColumn('is_auto_checked_out');
        });
    }
};
