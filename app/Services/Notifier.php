<?php

namespace App\Services;

use App\Enums\NotificationType;
use App\Jobs\SendNotification;
use App\Models\Notification;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class Notifier
{
    const CHUNK_SIZE = 500;

    public static function send(iterable $accounts, string $type, string $title, string $message, ?Model $notifiable = null): void
    {
        $jobs = self::makeJobs($accounts, $type, $title, $message, $notifiable);

        if (empty($jobs)) {
            return;
        }

        DB::afterCommit(function () use ($jobs) {
            foreach ($jobs as $job) {
                dispatch($job);
            }
        });
    }

    public static function sendNow(iterable $accounts, string $type, string $title, string $message, ?Model $notifiable = null): void
    {
        foreach (self::makeJobs($accounts, $type, $title, $message, $notifiable) as $job) {
            dispatch_sync($job);
        }
    }

    public static function hasNotified(Collection $notifications, Model $account): bool
    {
        return $notifications->contains(fn (Notification $notification) => $notification->account_type === $account->getMorphClass() && $notification->account_id === $account->getKey());
    }

    private static function makeJobs(iterable $accounts, string $type, string $title, string $message, ?Model $notifiable): array
    {
        NotificationType::isListed($type);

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
                )))
            ->values()
            ->all();
    }
}
