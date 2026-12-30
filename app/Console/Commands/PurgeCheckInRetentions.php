<?php

namespace App\Console\Commands;

use App\Models\CheckInRetention;
use Illuminate\Console\Command;

class PurgeCheckInRetentions extends Command
{
    protected $signature = 'check-ins:purge-retained';

    protected $description = '보관 기간이 지난 탈퇴 회원의 분리 보관 출석 기록을 지운다';

    public function handle(): int
    {
        CheckInRetention::query()->expired()->delete();

        return self::SUCCESS;
    }
}
