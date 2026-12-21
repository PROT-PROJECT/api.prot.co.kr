<?php

namespace App\Jobs;

use App\Enums\NotificationSettingType;
use App\Enums\NotificationType;
use App\Models\Notice;
use App\Models\Notification;
use App\Models\PushToken;
use App\Utils\AuthUtils;
use App\Utils\StringUtils;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Str;

class SendNotification implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    const QUIET_STARTED_HOUR = 21;
    const QUIET_ENDED_HOUR = 8;

    const MARKETING_LABEL = '(광고)';

    const MARKETING_OPT_OUT_GUIDE = '무료 수신거부: 마이페이지 > 알림설정 > 프로모션';

    public $tries = 1;

    public function __construct(
        public string $accountType,
        public array $accountIds,
        public string $type,
        public string $title,
        public string $message,
        public ?string $notifiableType,
        public ?int $notifiableId,
    ) {
    }

    public function handle(): void
    {
        $settingType = NotificationType::getSettingType($this->type);

        $accounts = $this->accountQuery()
            ->whereIn('id', $this->accountIds)
            ->when($settingType !== null, fn (Builder $query) => $query->whereNotificationEnabled($settingType))
            ->get();

        if ($accounts->isEmpty()) {
            return;
        }

        $notificationIds = NotificationType::isListed($this->type) ? $this->saveNotifications($accounts) : collect();

        if (NotificationType::isMarketing($this->type) && self::isQuietTime(now())) {
            return;
        }

        $this->dispatchPushes($accounts, $notificationIds);
    }

    public static function isQuietTime(Carbon $at): bool
    {
        return $at->hour >= self::QUIET_STARTED_HOUR || $at->hour < self::QUIET_ENDED_HOUR;
    }

    private function saveNotifications(Collection $accounts): SupportCollection
    {
        $now = now();

        Notification::query()->insert($accounts->map(fn (Model $account) => [
            'account_type' => $this->accountType,
            'account_id' => $account->getKey(),
            'type' => $this->type,
            'title' => $this->title,
            'message' => $this->message,
            'notifiable_type' => $this->notifiableType,
            'notifiable_id' => $this->notifiableId,
            'read_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ])->all());

        return Notification::query()
            ->where('account_type', $this->accountType)
            ->whereIn('account_id', $accounts->modelKeys())
            ->where('type', $this->type)
            ->where('notifiable_type', $this->notifiableType)
            ->where('notifiable_id', $this->notifiableId)
            ->where('created_at', $now)
            ->pluck('id', 'account_id');
    }

    private function dispatchPushes(Collection $accounts, SupportCollection $notificationIds): void
    {
        $pushAccountIds = $this->accountQuery()
            ->whereIn('id', $accounts->modelKeys())
            ->whereNotificationEnabled(NotificationSettingType::PUSH)
            ->when(NotificationType::isMarketing($this->type), fn (Builder $query) => $query->whereNotificationEnabled(NotificationSettingType::PROMOTION))
            ->pluck('id');

        $appPath = AuthUtils::getAppPath(Relation::getMorphedModel($this->accountType));
        $notifiable = NotificationType::readsNotifiable($this->type, $appPath) ? $this->findNotifiable() : null;
        $url = NotificationType::getUrl($this->type, $appPath, $this->notifiableType, $this->notifiableId, $notifiable);
        [$title, $message] = NotificationType::isMarketing($this->type) ? $this->getMarketingPushContent() : [$this->title, $this->message];

        PushToken::query()
            ->where('account_type', $this->accountType)
            ->whereIn('account_id', $pushAccountIds)
            ->get()
            ->each(fn (PushToken $pushToken) => SendPush::dispatch(
                $pushToken->id,
                $pushToken->account_type,
                $pushToken->account_id,
                $title,
                $message,
                $url ?? "{$appPath}/notifications",
                $notificationIds->get($pushToken->account_id),
                NotificationType::getCenterId($this->type, $appPath, $url, $notifiable, $accounts->find($pushToken->account_id)),
            ));
    }

    private function getMarketingPushContent(): array
    {
        $center = Notice::withTrashed()->with('center')->findOrFail($this->notifiableId)->center;
        $contact = $center->contact === null ? $center->address : StringUtils::addHyphen($center->contact);
        $title = Str::ltrim(Str::chopStart($this->title, self::MARKETING_LABEL));

        return [
            self::MARKETING_LABEL . " {$title}",
            self::MARKETING_LABEL . " {$center->name} ({$contact}) {$this->message}\n" . self::MARKETING_OPT_OUT_GUIDE,
        ];
    }

    private function accountQuery(): Builder
    {
        return Relation::getMorphedModel($this->accountType)::query();
    }

    private function findNotifiable(): ?Model
    {
        if ($this->notifiableType === null) {
            return null;
        }

        $notifiableClass = Relation::getMorphedModel($this->notifiableType);

        return $notifiableClass::query()->with(NotificationType::getNotifiableRelations()[$notifiableClass] ?? [])->find($this->notifiableId);
    }
}
