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

/*
 * 매분 돈다 (Kernel 스케줄). 수업 30분 전(LESSON_REMINDER)과 수업일지 미작성(JOURNAL_MISSING) 알림을 만든다.
 * 두 알림 모두 같은 수업에 받는 사람마다 한 번이다. 이미 있는지 보는 알림은 30일 뒤 지워지지만 그때는 조건 시각을 지난다.
 * 이용요금 결제가 끝난 센터의 수업은 앱에서 열거나 일지를 쓸 수 없어 보내지 않는다 (고객 답 12-14, Center::isUsable)
 */
class SendLessonReminders extends Command
{
    protected $signature = 'notifications:lesson-reminders';

    protected $description = '수업 30분 전 알림과 수업일지 미작성 알림을 만든다';

    // 수업 몇 분 전에 알리는지
    const REMINDER_MINUTES = 30;

    public function handle(): int
    {
        $this->sendLessonReminders();
        $this->sendJournalMissing();

        return self::SUCCESS;
    }

    /*
     * 30분 안에 시작하는 예정 수업의 회원(명부 user_id 가 있을 때)과 트레이너에게 보낸다 (정해야할것 15-F10).
     * 시작 30분 안에 잡히거나 옮겨진 수업(회원 예약 변경, 관리자 수업 수정)과 관리자가 예정으로 되돌린 수업은 "30분 전" 문구가 맞지 않아 보내지 않는다.
     * 알림을 보낸 뒤 관리자가 수업을 늦추면 새 시각 30분 전에 다시 보낸다 (다시 잡기 전에 보낸 알림은 이미 보냈는지 볼 때 빼고 본다)
     */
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
            // 다시 잡기 전에 보낸 알림은 빼고 이미 보냈는지 본다. 지금 잡힌 일정의 알림은 시작 30분 전부터 보내서 늘 그 일정을 잡은 뒤에 만들어진다
            $scheduleSetAt = $this->getScheduleSetAt($lesson);
            $lesson->setRelation('notifications', $lesson->notifications->filter(fn (Notification $notification) => Carbon::parse($notification->created_at)->gt($scheduleSetAt)));

            $startedAt = Carbon::parse($lesson->scheduled_started_at);
            // 0시 30분 전 수업은 다음 날 수업이다
            $day = $startedAt->isSameDay($now) ? '오늘' : '내일';
            $message = "{$day} {$startedAt->format('H:i')} PT 30분 전이에요.";

            $this->sendOnce($lesson, $lesson->centerUser->user, NotificationType::LESSON_REMINDER, "{$lesson->trainer->name} 트레이너", $message);
            $this->sendOnce($lesson, $lesson->trainer, NotificationType::LESSON_REMINDER, $lesson->centerUser->name, $message);
        }
    }

    // 수업의 지금 일정을 잡은 때. 시작 시각을 옮기거나 예정으로 되돌린 수업은 그때(rescheduled_at), 아니면 수업을 만든 때다
    private function getScheduleSetAt(Lesson $lesson): Carbon
    {
        return Carbon::parse($lesson->rescheduled_at ?? $lesson->created_at);
    }

    /*
     * 그 수업을 가리키는 같은 종류 알림이 이 계정에게 없을 때만 보낸다 ($lesson->notifications 에 그 종류를 읽어 둔다).
     * 수업 단위로 보면 회원 알림을 저장한 뒤 명령이 멈췄을 때 다음 분에 트레이너 알림이 영영 빠진다.
     * 명부 user 가 빈 회원(앱 미연동)은 받는 사람이 없어 보내지 않는다. 회원과 트레이너는 id 가 겹쳐 계정 종류도 같이 본다
     */
    private function sendOnce(Lesson $lesson, User|Trainer|null $account, string $type, string $title, string $message): void
    {
        $isSent = $account !== null && Notifier::hasNotified($lesson->notifications->where('type', $type), $account);

        if ($account === null || $isSent) {
            return;
        }

        Notifier::sendNow([$account], $type, $title, $message, $lesson);
    }

    /*
     * 끝난 지 24시간이 지나도 일지를 작성하지 않은 수업(일지가 없거나 저장하지 않은 수업, saved_at 이 빈 수업)의 트레이너에게 한 번 보낸다 (정해야할것 08-G).
     * 지난 수업 기록에서 저장만 하고 회원에게 보내지 않은 일지는 작성한 것으로 본다
     * 48시간 아래 경계는 처음 배포할 때 지난 수업 알림이 한꺼번에 생기지 않게 한다. 탈퇴한 트레이너는 알림 잡이 뺀다
     */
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
