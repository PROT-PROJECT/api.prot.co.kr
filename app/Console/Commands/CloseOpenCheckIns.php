<?php

namespace App\Console\Commands;

use App\Models\CheckIn;
use Carbon\Carbon;
use Illuminate\Console\Command;

/*
 * 입장 후 CheckIn::AUTO_CHECK_OUT_HOURS(6시간)가 지난 출석을 퇴장 처리한다 (사용자 지시 12-09, 정해야할것 04-N). 10분마다 돈다 (Console\Kernel)
 * 퇴장은 회원이 운동을 끝낸 시각으로 남고(CenterUser::checkOutAfterWorkout, 사용자 결정 12-15), 운동을 끝내지 않은 출석만 이 명령이 채운다.
 * 퇴장 시각은 명령이 돈 시각이 아니라 입장 시각 + 6시간이다. 그 전에 시작한 운동을 뒤에 끝내면 그 시각으로 바뀐다 (CheckIn::canCheckOutAfter)
 * 비콘, QR 입장 모두 같고, 지난 날 퇴장 없이 남은 출석도 같은 값으로 채운다
 * 실제로 나간 시각이 아니라서 자동 퇴장(is_auto_checked_out 1)으로 남긴다. 회원앱 최근 출석과 관리자 체크인 목록이 퇴장 시각과 머문 시간을 보여주지 않는다 (사용자 결정 12-10)
 */
class CloseOpenCheckIns extends Command
{
    protected $signature = 'check-ins:close-open';

    protected $description = '입장 후 6시간이 지난 출석의 퇴장 시각을 입장 시각 + 6시간으로 채운다';

    public function handle(): int
    {
        CheckIn::query()
            ->whereNull('checked_out_at')
            ->where('checked_in_at', '<=', now()->subHours(CheckIn::AUTO_CHECK_OUT_HOURS)->format('Y-m-d H:i:s'))
            // 읽는 중에 checked_out_at 을 채워 조건에서 빠지므로, 몇 번째부터(offset)가 아니라 마지막 id 다음부터 나눠 읽는다
            ->eachById(fn (CheckIn $checkIn) => $this->checkOut($checkIn));

        return self::SUCCESS;
    }

    // 관리자가 그사이 퇴장 시각을 넣었으면 덮어쓰지 않게 비어 있을 때만 채운다
    private function checkOut(CheckIn $checkIn): void
    {
        CheckIn::query()
            ->whereKey($checkIn->id)
            ->whereNull('checked_out_at')
            ->update([
                'checked_out_at' => Carbon::parse($checkIn->checked_in_at)->addHours(CheckIn::AUTO_CHECK_OUT_HOURS)->format('Y-m-d H:i:s'),
                'is_auto_checked_out' => 1,
            ]);
    }
}
