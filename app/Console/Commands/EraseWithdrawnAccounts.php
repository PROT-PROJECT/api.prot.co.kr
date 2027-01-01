<?php

namespace App\Console\Commands;

use App\Models\CheckInRetention;
use App\Models\Owner;
use App\Models\Trainer;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Throwable;

/*
 * 탈퇴하고 7일(계정 복구 기간)이 지난 회원, 트레이너, 직접 탈퇴한 대표 계정의 개인정보를 지운다 (사용자 지시 12-14, 정해야할것 16-7). 매일 돈다 (Console\Kernel)
 * 회원앱, 트레이너앱의 탈퇴와 관리자의 탈퇴 처리가 모두 대상이다. 지우는 범위는 ErasesPersonalInfo 에 있다
 * 대표는 직접 탈퇴(withdrawn_at)한 계정만 지운다. 관리자가 지운 대표는 지우지 않는다. 센터와 거래 기록은 남긴다
 */
class EraseWithdrawnAccounts extends Command
{
    protected $signature = 'accounts:erase-withdrawn';

    protected $description = '탈퇴하고 7일이 지난 회원, 트레이너, 대표 계정의 개인정보를 지운다';

    public function handle(): int
    {
        $hasFailed = false;

        foreach ([User::class, Trainer::class, Owner::class] as $accountClass) {
            $accountClass::query()->wherePersonalInfoErasable()->eachById(function (User|Trainer|Owner $account) use (&$hasFailed) {
                // 한 계정에서 난 오류로 다른 계정이 밀리지 않게 기록만 하고 넘어간다. 다 지운 시각이 비어 있어 다음 날 다시 지운다
                try {
                    $account->erasePersonalInfo();
                } catch (Throwable $exception) {
                    report($exception);
                    $hasFailed = true;
                }
            });
        }

        // 이미 개인정보를 지운 회원에게 출석 횟수와 경험치가 남아 있으면 지운다 (경험치를 남기던 때에 지운 계정)
        User::onlyTrashed()
            ->whereNotNull('personal_info_erased_at')
            ->where(fn (Builder $query) => $query->where('xp', '>', 0)->orWhere('attendance_count', '>', 0)->orWhereNotNull('representative_title')->orWhereHas('xpHistories'))
            ->eachById(fn (User $user) => $user->eraseGrowth());

        // 이미 개인정보를 지운 회원의 출석이 남아 있으면 이름과 시각만 분리해 보관한다 (출석을 분리하기 전에 지운 계정)
        User::onlyTrashed()
            ->whereNotNull('personal_info_erased_at')
            ->whereExists(fn ($query) => $query->selectRaw('1')->from('check_ins')->join('center_users', 'center_users.id', '=', 'check_ins.center_user_id')->whereColumn('center_users.user_id', 'users.id'))
            ->eachById(fn (User $user) => CheckInRetention::separate($user->centerUsers()->withTrashed()->pluck('id')));

        return $hasFailed ? self::FAILURE : self::SUCCESS;
    }
}
