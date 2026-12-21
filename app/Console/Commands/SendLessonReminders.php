<?php

namespace App\Console\Commands;

use App\Enums\LessonStatus;
use App\Enums\NotificationType;
use App\Models\Lesson;
use App\Models\Notification;
use App\Services\Notifier;
use App\Models\Trainer;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\MorphMany;

class SendLessonReminders extends Command
{
    protected $signature = 'notifications:lesson-reminders';

    protected $description = '수업 30분 전 알림과 수업일지 미작성 알림을 만든다';

    const REMINDER_MINUTES = 30;

    public function handle(): int
    {
        $this->sendLessonReminders();
        $this->sendJournalMissing();

        return self::SUCCESS;
    }

    private function sendLessonReminders(): void
    {
        $now = now();

        $lessons = Lesson::query()
            ->with([
                'centerUser.user',
                'trainer',
                'notifications' => fn (MorphMany $query) => $query->where('type', NotificationType::LESSON_REMINDER),
            ])
            ->whereHas('center', fn (Builder $centerQuery) => $centerQuery->whereUsable())
            ->where('status', LessonStatus::SCHEDULED)
            ->where('scheduled_started_at', '>', $now)
            ->where('scheduled_started_at', '<=', $now->copy()->addMinutes(self::REMINDER_MINUTES))
            ->get()
            ->filter(fn (Lesson $lesson) => $this->getScheduleSetAt($lesson)->lt(Carbon::parse($lesson->scheduled_started_at)->subMinutes(self::REMINDER_MINUTES)));

        foreach ($lessons as $lesson) {
            $scheduleSetAt = $this->getScheduleSetAt($lesson);
            $lesson->setRelation('notifications', $lesson->notifications->filter(fn (Notification $notification) => Carbon::parse($notification->created_at)->gt($scheduleSetAt)));

            $startedAt = Carbon::parse($lesson->scheduled_started_at);
            $day = $startedAt->isSameDay($now) ? '오늘' : '내일';
            $message = "{$day} {$startedAt->format('H:i')} PT 30분 전이에요.";

            $this->sendOnce($lesson, $lesson->centerUser->user, NotificationType::LESSON_REMINDER, "{$lesson->trainer->name} 트레이너", $message);
            $this->sendOnce($lesson, $lesson->trainer, NotificationType::LESSON_REMINDER, $lesson->centerUser->name, $message);
        }
    }

    private function getScheduleSetAt(Lesson $lesson): Carbon
    {
        return Carbon::parse($lesson->rescheduled_at ?? $lesson->created_at);
    }

    private function sendOnce(Lesson $lesson, User|Trainer|null $account, string $type, string $title, string $message): void
    {
        $isSent = $account !== null && Notifier::hasNotified($lesson->notifications->where('type', $type), $account);

        if ($account === null || $isSent) {
            return;
        }

        Notifier::sendNow([$account], $type, $title, $message, $lesson);
    }

    private function sendJournalMissing(): void
    {
        $now = now();

        $lessons = Lesson::query()
            ->with([
                'trainer',
                'notifications' => fn (MorphMany $query) => $query->where('type', NotificationType::JOURNAL_MISSING),
            ])
            ->whereHas('center', fn (Builder $centerQuery) => $centerQuery->whereUsable())
            ->where('status', LessonStatus::COMPLETED)
            ->where('ended_at', '<=', $now->copy()->subHours(24)->format('Y-m-d H:i:s'))
            ->where('ended_at', '>=', $now->copy()->subHours(48)->format('Y-m-d H:i:s'))
            ->whereDoesntHave('journal', fn (Builder $journalQuery) => $journalQuery->whereNotNull('saved_at'))
            ->get();

        foreach ($lessons as $lesson) {
            $this->sendOnce($lesson, $lesson->trainer, NotificationType::JOURNAL_MISSING, '아직 작성하지 않은 수업 일지가 있어요!', '놓치지 말고 일지를 작성해주세요');
        }
    }
}
