<?php

namespace App\Console\Commands;

use App\Models\CheckIn;
use Carbon\Carbon;
use Illuminate\Console\Command;

class CloseOpenCheckIns extends Command
{
    protected $signature = 'check-ins:close-open';

    protected $description = '입장 후 6시간이 지난 출석의 퇴장 시각을 입장 시각 + 6시간으로 채운다';

    public function handle(): int
    {
        CheckIn::query()
            ->whereNull('checked_out_at')
            ->where('checked_in_at', '<=', now()->subHours(CheckIn::AUTO_CHECK_OUT_HOURS)->format('Y-m-d H:i:s'))
            ->eachById(fn (CheckIn $checkIn) => $this->checkOut($checkIn));

        return self::SUCCESS;
    }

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
