<?php

namespace App\Jobs;

use App\Enums\ConsentDocument;
use App\Enums\NotificationSettingType;
use App\Enums\NotificationType;
use App\Models\Notice;
use App\Models\Notification;
use App\Models\Owner;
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

/*
 * 받는 사람 묶음 하나에 알림 하나를 보낸다 (App\Services\Notifier 가 넣는다). 묶음은 한 계정 종류(회원 user, 트레이너 trainer)다.
 * 설정 항목 확인, 알림 목록 저장, 기기마다 푸시 잡 넣기 순서다.
 * 마케팅 알림(이벤트 게시)의 푸시는 마케팅 수신에 동의한 사람에게만, 밤이 아닐 때만 보내고 광고 표시를 붙인다 (사용자 지시 12-14, getMarketingPushContent)
 */
class SendNotification implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    // 마케팅 알림 푸시를 보내지 않는 시각 (알림설정 안내 "야간(21:00~08:00)에는 마케팅 알림이 발송되지 않아요.")
    const QUIET_STARTED_HOUR = 21;
    const QUIET_ENDED_HOUR = 8;

    // 마케팅 알림 푸시에 붙이는 광고 표시. 법에 정해진 표기라 괄호나 띄어쓰기를 바꾸지 않는다 (정보통신망법 시행령 별표 6)
    const MARKETING_LABEL = '(광고)';

    // 마케팅 알림 푸시 끝에 쓰는 무료 수신거부 방법 (사용자 지시 12-14). 앱 마이의 알림 설정에 있는 헬스장 광고를 가리켜서, 그 메뉴를 옮기거나 이름을 바꾸면 같이 바꾼다
    const MARKETING_OPT_OUT_GUIDE = '무료 수신거부: 마이페이지 > 알림설정 > 헬스장 광고';

    // 다시 돌면 이미 넣은 알림 행이 겹쳐서 한 번만 돈다. 기기 푸시 실패는 SendPush 가 따로 다시 보낸다
    public $tries = 1;

    // 승격 속성이 아니어야 배포 전에 큐에 넣은 작업을 꺼내도 기본값이 있다
    public ?string $subjectType = null;
    public ?int $subjectId = null;

    // $accountType 은 morph 값(AppServiceProvider), $accountIds 는 그 계정 표의 id 다
    public function __construct(
        public string $accountType,
        public array $accountIds,
        public string $type,
        public string $title,
        public string $message,
        public ?string $notifiableType,
        public ?int $notifiableId,
        ?string $subjectType = null,
        ?int $subjectId = null,
    ) {
        $this->subjectType = $subjectType;
        $this->subjectId = $subjectId;
    }

    public function handle(): void
    {
        $settingType = NotificationType::getSettingType($this->type);

        // 탈퇴(soft delete)한 사람은 빠진다. 설정 항목을 끈 사람은 목록에도 남기지 않고 푸시도 보내지 않는다 (정해야할것 15-F2)
        $accounts = $this->accountQuery()
            ->whereIn('id', $this->accountIds)
            ->when($settingType !== null, fn (Builder $query) => $query->whereNotificationEnabled($settingType))
            ->get();

        if ($accounts->isEmpty()) {
            return;
        }

        // 알림 화면에 남긴 알림 (받는 계정 id => 알림 id). 메시지처럼 남기지 않는 종류는 비어 있다
        $notificationIds = NotificationType::isListed($this->type) ? $this->saveNotifications($accounts) : collect();

        // 대표는 웹 알림 목록만 쓴다. 푸시 기기와 알림 설정이 없다
        if ($this->accountType === (new Owner())->getMorphClass()) {
            return;
        }

        // 밤에 게시한 이벤트는 Notice::pushIfPublished 가 아침까지 미룬다. 여기는 21시 직전에 큐에 넣은 알림이 21시를 넘겨 처리될 때를 막는다
        if (NotificationType::isMarketing($this->type) && self::isQuietTime(now())) {
            return;
        }

        $this->dispatchPushes($accounts, $notificationIds);
    }

    // 마케팅 알림 푸시를 보내지 않는 시각인지 (Asia/Seoul 21:00 부터 08:00 전까지)
    public static function isQuietTime(Carbon $at): bool
    {
        return $at->hour >= self::QUIET_STARTED_HOUR || $at->hour < self::QUIET_ENDED_HOUR;
    }

    // 지금 이 계정에 지점 광고 푸시를 보내도 되는지. 큐에 넣은 뒤에 바뀔 수 있어 SendPush 가 보낼 때마다 다시 본다
    public static function canSendMarketing(string $accountType, int $accountId, int $centerId): bool
    {
        if (self::isQuietTime(now())) {
            return false;
        }

        $accountClass = Relation::getMorphedModel($accountType);

        return $accountClass::query()
            ->whereKey($accountId)
            ->whereNotificationEnabled(NotificationSettingType::PUSH)
            ->whereNotificationEnabled(NotificationType::getSettingType(NotificationType::EVENT_PUBLISHED))
            ->whereHas('consentRecords', fn (Builder $consentQuery) => $consentQuery
                ->where('document', ConsentDocument::MARKETING)
                ->where('center_id', $centerId)
                ->whereNull('withdrawn_at'))
            ->exists();
    }

    // 받는 사람마다 알림을 한 번에 남기고, 푸시를 열면 그 알림을 읽음으로 바꾸게 받는 계정 id => 알림 id 를 돌려준다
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
            'subject_type' => $this->subjectType,
            'subject_id' => $this->subjectId,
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

    // 푸시 알림 허용을 끈 사람과 마케팅 수신에 동의하지 않은 사람(마케팅 알림일 때)은 목록에만 남는다. 기기마다 잡이 따로라 한 기기의 실패가 다른 기기 푸시를 막지 않는다
    private function dispatchPushes(Collection $accounts, SupportCollection $notificationIds): void
    {
        $marketingCenterId = NotificationType::isMarketing($this->type) ? Notice::withTrashed()->findOrFail($this->notifiableId)->center_id : null;

        $pushAccountIds = $this->accountQuery()
            ->whereIn('id', $accounts->modelKeys())
            ->whereNotificationEnabled(NotificationSettingType::PUSH)
            // 지점 광고는 그 지점 광고에 동의한 사람에게만 보낸다
            ->when($marketingCenterId !== null, fn (Builder $query) => $query->whereHas('consentRecords', fn (Builder $consentQuery) => $consentQuery
                ->where('document', ConsentDocument::MARKETING)
                ->where('center_id', $marketingCenterId)
                ->whereNull('withdrawn_at')))
            ->pluck('id');

        // 푸시를 누르면 앱이 열 주소 (NotificationType::getUrl). 갈 곳이 없는 알림은 받는 사람 앱의 알림 화면이다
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
                // 그 화면을 열기 전에 트레이너앱이 고를 지금 센터. 그 센터를 쓸 수 있는지는 받는 사람마다 다르다 (getCenterId)
                NotificationType::getCenterId($this->type, $appPath, $url, $notifiable, $accounts->find($pushToken->account_id)),
                $marketingCenterId,
            ));
    }

    /*
     * 마케팅 알림 푸시의 [제목, 내용]. 시작에 (광고)와 보내는 헬스장 이름, 전화번호(없으면 주소), 끝에 무료 수신거부 방법을 적는다 (정보통신망법 시행령 별표 6).
     * 앱 안에서 여는 알림 목록에는 붙이지 않는다. 대표가 제목에 직접 (광고)를 적었으면 겹치지 않게 떼고 붙인다
     */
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

    // 받는 계정 표의 쿼리 (회원 User, 트레이너 Trainer)
    private function accountQuery(): Builder
    {
        return Relation::getMorphedModel($this->accountType)::query();
    }

    // 알림이 가리키는 행. 가리키는 행이 없는 알림이거나 그사이 지워졌으면 null 이다
    private function findNotifiable(): ?Model
    {
        if ($this->notifiableType === null) {
            return null;
        }

        $notifiableClass = Relation::getMorphedModel($this->notifiableType);

        return $notifiableClass::query()->with(NotificationType::getNotifiableRelations()[$notifiableClass] ?? [])->find($this->notifiableId);
    }
}
