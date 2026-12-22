<?php

namespace App\Console\Commands;

use App\Services\HolidaySync;
use Illuminate\Console\Command;

/*
 * 올해와 내년 공휴일을 공공데이터포털 특일 정보 API 에서 받아 등록한다 (사용자 지시 12-14, 정해야할것 00-12). 매일 새벽에 돈다 (Console\Kernel)
 * 내년까지 미리 받아서 연초에 API 가 실패해도 새해 첫날을 평일로 보지 않는다
 */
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
