<?php

namespace App\Console\Commands;

use App\Models\Trainer;
use App\Models\User;
use Illuminate\Console\Command;
use Throwable;

class EraseWithdrawnAccounts extends Command
{
    protected $signature = 'accounts:erase-withdrawn';

    protected $description = '탈퇴하고 7일이 지난 회원, 트레이너 계정의 개인정보를 지운다';

    public function handle(): int
    {
        $hasFailed = false;

        foreach ([User::class, Trainer::class] as $accountClass) {
            $accountClass::query()->wherePersonalInfoErasable()->eachById(function (User|Trainer $account) use (&$hasFailed) {
                try {
                    $account->erasePersonalInfo();
                } catch (Throwable $exception) {
                    report($exception);
                    $hasFailed = true;
                }
            });
        }

        return $hasFailed ? self::FAILURE : self::SUCCESS;
    }
}
