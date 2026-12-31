<?php

namespace App\Console\Commands;

use App\Enums\NotificationType;
use App\Models\Routine;
use App\Models\Trainer;
use App\Models\TrainerUser;
use App\Services\Notifier;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/*
 * 매분 돈다 (Kernel 스케줄). 트레이너가 회원 일지(저장한 루틴)에 켠 시작 알림을 반복 요일의 그 시각에 회원에게 보낸다 (Figma 수정본 회원 일지 작성 1:12321 반복 / 알림).
 * 명령이 몇 분 밀려도 빠지지 않게 CATCH_UP_MINUTES 안에 지난 시각까지 보고, 같은 루틴은 하루 한 번만 보낸다 (그날 만든 이 루틴의 알림이 있으면 보내지 않는다).
 *   그 시각이 지난 뒤에 저장한 루틴은 밀린 알림과 구분되지 않아서, 저장한 때(updated_at)가 그날 알림 시각보다 늦으면 그날은 보내지 않는다
 * 자정을 넘겨 밀린 알림은 다음 날 요일과 맞지 않아 보내지 않는다. 명부 user 가 빈 회원(앱 미연동, 탈퇴)은 받는 사람이 없어 보내지 않는다.
 * 회원은 지금 센터 명부의 루틴만 보므로(회원 루틴 확인) 지워진 명부 행의 루틴과 지금 센터가 바뀐 회원의 루틴은 보내지 않는다.
 * 이용요금 결제가 끝난 센터의 루틴도 회원이 열 수 없어 보내지 않는다 (고객 답 12-14, Center::isUsable).
 * 일지를 쓴 트레이너가 그 회원의 담당이 아니게 됐거나(TrainerUser 없음, 다른 트레이너에게 넘어감) 그 센터에서 퇴사, 탈퇴했거나 이용이 정지됐으면 알림을 끌 사람이 없어 보내지 않는다 (Trainer::whereLinkedTo)
 */
class SendRoutineReminders extends Command
{
    protected $signature = 'notifications:routine-reminders';

    protected $description = '회원 일지의 시작 알림을 반복 요일 그 시각에 회원에게 보낸다';

    // 명령이 밀렸을 때 몇 분 전 시각까지 보내는지
    const CATCH_UP_MINUTES = 5;

    public function handle(): int
    {
        $now = now();
        $from = $now->copy()->subMinutes(self::CATCH_UP_MINUTES);

        $routines = Routine::query()
            ->saved()
            ->with([
                'centerUser.user',
                'trainer',
                'notifications' => fn (MorphMany $query) => $query
                    ->where('type', NotificationType::ROUTINE_REMINDER)
                    ->where('created_at', '>=', $now->copy()->startOfDay()->format('Y-m-d H:i:s')),
            ])
            ->whereHas('center', fn (Builder $centerQuery) => $centerQuery->whereUsable())
            ->where('is_start_alarm_on', 1)
            ->where('start_alarm_time', '<=', $now->format('H:i'))
            // 자정 직후에는 앞 날 시각을 보지 않는다 (그날 0시부터)
            ->when($from->isSameDay($now), fn ($query) => $query->where('start_alarm_time', '>', $from->format('H:i')))
            ->get()
            ->filter(fn (Routine $routine) => $routine->isRepeatedOn($now)
                && Carbon::parse($routine->updated_at)->lte($now->copy()->setTimeFromTimeString($routine->start_alarm_time)));

        foreach ($routines as $routine) {
            $user = $routine->centerUser->user;

            if ($user === null || $routine->centerUser->trashed() || $user->center_id !== $routine->center_id) {
                continue;
            }

            if (Notifier::hasNotified($routine->notifications, $user) || !Trainer::query()->whereNotSuspended()->whereKey($routine->trainer_id)->whereLinkedTo($routine->centerUser)->exists() || TrainerUser::isHandedOver($routine->trainer_id, $routine->center_user_id)) {
                continue;
            }

            // 다음 분 명령이 알림 행으로 보냈는지 확인하므로 저장을 기다린다 (Notifier::sendNow)
            Notifier::sendNow([$user], NotificationType::ROUTINE_REMINDER, "{$routine->trainer->name} 트레이너", "'{$routine->title}' 루틴을 시작할 시간이에요.", $routine);
        }

        return self::SUCCESS;
    }
}
