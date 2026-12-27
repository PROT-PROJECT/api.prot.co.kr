<?php

namespace App\Services;

use App\Enums\NotificationType;
use App\Jobs\SendNotification;
use App\Models\Center;
use App\Models\Notification;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * 알림을 만드는 사건이 부르는 곳 (설계서 15 알림.md "알림을 만들고 보내는 방법").
 * 설정 항목 확인, 알림 목록 저장, 기기 푸시는 SendNotification 잡이 받는 사람 묶음마다 한다
 */
class Notifier
{
    // 잡 하나가 맡는 받는 사람 수 (공지 하나에 회원 수백 명)
    const CHUNK_SIZE = 500;

    /*
     * $accounts: 받는 계정 (회원 User, 트레이너 Trainer). 명부 user 가 빈 회원(앱 미연동)의 null 은 여기서 빠진다.
     *   회원과 트레이너는 id 가 겹칠 수 있어 id 가 아니라 계정으로 받는다
     * $type: NotificationType
     * $title, $message: 카드 첫 줄과 둘째 줄이자 푸시 제목과 내용
     * $notifiable: 알림이 가리키는 행 (Lesson, PtBooking, Notice, Conversation 등). 같은 알림을 두 번 만들지 않는 확인과 푸시 주소에 쓴다
     *
     * 사건의 트랜잭션이 커밋된 뒤에 큐에 넣는다. 롤백되면 알림이 생기지 않고, 사건 요청은 저장과 푸시를 기다리지 않는다.
     * 잡의 afterCommit() 은 Laravel 10 sync 큐(테스트, 로컬 기본값)에서 지켜지지 않아 DB::afterCommit 으로 넣는다
     */
    public static function send(iterable $accounts, string $type, string $title, string $message, ?Model $notifiable = null, ?Model $subject = null): void
    {
        $jobs = self::makeJobs($accounts, $type, $title, $message, $notifiable, $subject);

        if (empty($jobs)) {
            return;
        }

        DB::afterCommit(function () use ($jobs) {
            foreach ($jobs as $job) {
                dispatch($job);
            }
        });
    }

    // 센터의 대표에게 가는 알림. 가리키는 행은 그 센터다
    public static function sendToOwner(Center $center, string $type, string $title, string $message, ?Model $subject = null): void
    {
        self::send([$center->owner], $type, $title, $message, $center, $subject);
    }

    /*
     * 알림 목록을 바로 저장하고 기기 푸시만 큐에 넣는다. 매분 도는 스케줄 명령(notifications:lesson-reminders)이 쓴다.
     * 다음 분 명령이 "이미 보냈는지" 를 알림 행으로 확인하므로 큐가 밀려도 같은 알림을 다시 만들지 않게 저장을 기다린다
     */
    public static function sendNow(iterable $accounts, string $type, string $title, string $message, ?Model $notifiable = null): void
    {
        foreach (self::makeJobs($accounts, $type, $title, $message, $notifiable) as $job) {
            dispatch_sync($job);
        }
    }

    /*
     * 읽어 둔 알림 가운데 이 계정에게 간 알림이 있는지 (매분 도는 스케줄 명령이 같은 알림을 한 번만 만드는 확인).
     * 회원과 트레이너는 id 가 겹쳐 계정 종류도 같이 본다
     */
    public static function hasNotified(Collection $notifications, Model $account): bool
    {
        return $notifications->contains(fn (Notification $notification) => $notification->account_type === $account->getMorphClass() && $notification->account_id === $account->getKey());
    }

    // 계정 종류(account_type)마다 받는 사람을 CHUNK_SIZE 씩 나눈 잡
    /** @return SendNotification[] */
    private static function makeJobs(iterable $accounts, string $type, string $title, string $message, ?Model $notifiable, ?Model $subject = null): array
    {
        // 알 수 없는 종류면 큐로 넘어가기 전에 사건 요청에서 바로 터지게 한다
        NotificationType::isListed($type);

        // 칸 길이를 넘는 글(긴 메시지 글, 반려 사유)은 자른다. FCM 내용 크기 제한(4KB)도 이 길이로 넘지 않는다
        $title = Str::substr($title, 0, Notification::TITLE_MAX_LENGTH);
        $message = Str::substr($message, 0, Notification::MESSAGE_MAX_LENGTH);

        return collect($accounts)
            ->filter()
            ->groupBy(fn (Model $account) => $account->getMorphClass())
            ->flatMap(fn (Collection $typeAccounts, string $accountType) => $typeAccounts
                ->map(fn (Model $account) => $account->getKey())
                ->unique()
                ->values()
                ->chunk(self::CHUNK_SIZE)
                ->map(fn (Collection $chunkAccountIds) => new SendNotification(
                    $accountType,
                    $chunkAccountIds->values()->all(),
                    $type,
                    $title,
                    $message,
                    $notifiable?->getMorphClass(),
                    $notifiable?->getKey(),
                    $subject?->getMorphClass(),
                    $subject?->getKey(),
                )))
            ->values()
            ->all();
    }
}
