<?php

namespace App\Console\Commands;

use App\Enums\NotificationType;
use App\Models\Routine;
use App\Models\Trainer;
use App\Services\Notifier;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\MorphMany;

class SendRoutineReminders extends Command
{
    protected $signature = 'notifications:routine-reminders';

    protected $description = '회원 일지의 시작 알림을 반복 요일 그 시각에 회원에게 보낸다';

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
            ->when($from->isSameDay($now), fn ($query) => $query->where('start_alarm_time', '>', $from->format('H:i')))
            ->get()
            ->filter(fn (Routine $routine) => $routine->isRepeatedOn($now)
                && Carbon::parse($routine->updated_at)->lte($now->copy()->setTimeFromTimeString($routine->start_alarm_time)));

        foreach ($routines as $routine) {
            $user = $routine->centerUser->user;

            if ($user === null || $routine->centerUser->trashed() || $user->center_id !== $routine->center_id) {
                continue;
            }

            if (Notifier::hasNotified($routine->notifications, $user) || !Trainer::query()->whereNotSuspended()->whereKey($routine->trainer_id)->whereLinkedTo($routine->centerUser)->exists()) {
                continue;
            }

            Notifier::sendNow([$user], NotificationType::ROUTINE_REMINDER, "{$routine->trainer->name} 트레이너", "'{$routine->title}' 루틴을 시작할 시간이에요.", $routine);
        }

        return self::SUCCESS;
    }
}
