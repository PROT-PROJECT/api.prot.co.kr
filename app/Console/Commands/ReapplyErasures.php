<?php

namespace App\Console\Commands;

use App\Models\Owner;
use App\Models\Trainer;
use App\Models\User;
use App\Services\ErasureLedger;
use Illuminate\Console\Command;
use Throwable;

/*
 * DB 백업을 복원한 뒤 손으로 돌린다. 예약 작업에 넣지 않는다.
 * 기본은 다시 지울 계정만 보여 주고, --apply 를 주면 지운다. --record 는 이미 지운 계정을 DB 에서 읽어 목록에 채운다 (복원 전에 돌린다)
 */
class ReapplyErasures extends Command
{
    protected $signature = 'accounts:reapply-erasures {--apply : 실제로 다시 지운다} {--record : 지금 DB 의 지운 계정을 목록에 채운다}';

    protected $description = '백업에서 되살아난 탈퇴 계정의 개인정보를 다시 지운다';

    public function handle(): int
    {
        if ($this->option('record')) {
            $failedCount = 0;

            foreach ([User::class, Trainer::class, Owner::class] as $accountClass) {
                $accountClass::onlyTrashed()->whereNotNull('personal_info_erased_at')
                    ->eachById(function (User|Trainer|Owner $account) use (&$failedCount) {
                        $failedCount += ErasureLedger::record($account, (string) $account->personal_info_erased_at) ? 0 : 1;
                    });
            }

            if ($failedCount === 0) {
                return self::SUCCESS;
            }

            $this->error("목록에 남기지 못한 계정 {$failedCount}건");

            return self::FAILURE;
        }

        $hasFailed = false;
        $count = 0;

        foreach (ErasureLedger::accounts() as [$account, $erasedAt]) {
            if ($account->personal_info_erased_at !== null) {
                continue;
            }

            $count++;
            $this->line("{$account->getMorphClass()} {$account->getKey()}");

            if (!$this->option('apply')) {
                continue;
            }

            try {
                // 탈퇴하기 전 백업으로 돌아갔으면 다시 탈퇴시킨다. 복구 기간이 지난 시각으로 두어 되살릴 수 없게 한다
                $deletedAt = $erasedAt->copy()->subDays($account::REJOIN_BLOCKED_DAYS);
                if (!$account->trashed()) {
                    $account->delete();
                }
                if ($deletedAt->lt($account->deleted_at)) {
                    $account->forceFill(['deleted_at' => $deletedAt->format('Y-m-d H:i:s')])->saveQuietly();
                }
                // 대표는 직접 탈퇴 표시가 있어야 매일 삭제가 다시 고른다 (신고로 남긴 것이 있으면 처리 뒤에 지운다)
                if ($account instanceof Owner && $account->withdrawn_at === null) {
                    $account->forceFill(['withdrawn_at' => $deletedAt->format('Y-m-d H:i:s')])->saveQuietly();
                }
                $account->erasePersonalInfo();
            } catch (Throwable $exception) {
                report($exception);
                $hasFailed = true;
            }
        }

        $this->info($this->option('apply') ? "다시 지운 계정 {$count}건" : "다시 지울 계정 {$count}건 (--apply 로 지운다)");

        return $hasFailed ? self::FAILURE : self::SUCCESS;
    }
}
