<?php

namespace App\Console\Commands;

use App\Services\HolidaySync;
use Illuminate\Console\Command;

class SyncHolidays extends Command
{
    protected $signature = 'holidays:sync';

    protected $description = '공공데이터포털 특일 정보 API 에서 올해와 내년 공휴일을 받아 등록한다';

    public function handle(HolidaySync $holidaySync): int
    {
        foreach ([now()->year, now()->year + 1] as $year) {
            $this->info("{$year}년 공휴일 {$holidaySync->sync($year)}일 등록");
        }

        return self::SUCCESS;
    }
}
