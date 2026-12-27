<?php

namespace App\Models;

use App\Enums\LessonConfirmStatus;
use App\Enums\ConsultationStatus;
use App\Enums\NotificationCategory;
use App\Enums\NotificationType;
use App\Utils\AuthUtils;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/*
 * 앱 안 알림 목록 한 줄. 만들기와 보내기는 App\Services\Notifier 가 한다.
 * 30일이 지나면 지우는 기록이라 soft delete 를 쓰지 않는다 (알림 화면 "30일 이전 알림은 자동으로 정리돼요.")
 */
class Notification extends BaseModel
{
    use HasFactory, MassPrunable;

    // 알림을 남겨 두는 날 수. 목록과 개수는 정리 스케줄이 돌기 전에도 이 안의 알림만 본다
    const KEEP_DAYS = 30;

    // 카드 첫 줄(푸시 제목), 둘째 줄(푸시 내용) 칸 길이
    const TITLE_MAX_LENGTH = 100;
    const MESSAGE_MAX_LENGTH = 500;

    protected $guarded = ['id'];

    protected $casts = [
    ];

    // model:prune 이 매일 지운다 (Kernel 스케줄)
    public function prunable(): Builder
    {
        return static::query()->where('created_at', '<', self::getKeepStartedAt());
    }

    public function scopeRecent(Builder $query): void
    {
        $query->where($query->qualifyColumn('created_at'), '>=', self::getKeepStartedAt());
    }

    public function scopeOfCategory(Builder $query, string $category): void
    {
        $query->whereIn($query->qualifyColumn('type'), NotificationType::typesOf($category));
    }

    // 알림 화면 목록 (회원, 트레이너가 같이 쓴다). $category 가 null 이면 칩 "전체" 다
    // 가리키는 행의 값으로 카드 주소나 센터를 만드는 알림(NotificationType::readsNotifiable)은 그 행과 그 행의 회원, 트레이너(getNotifiableRelations)를 같이 받는다 (NotificationResource 의 url, center_id)
    // 목록의 알림은 모두 $account 의 것이라 받는 계정으로 $account 를 붙여 둔다. center_id 가 그 계정이 쓸 수 있는 센터인지 볼 때 같은 센터는 한 번만 조회한다 (canUseCenterId)
    public static function getPageOf(Model $account, ?string $category, int $perPage, bool $unreadOnly = false, bool $unhandledOnly = false): LengthAwarePaginator
    {
        $page = static::query()
            ->whereMorphedTo('account', $account)
            ->recent()
            ->when($category !== null, function (Builder $query) use ($category) {
                $query->ofCategory($category);
            })
            ->when($unreadOnly, fn (Builder $query) => $query->whereNull('read_at'))
            ->when($unhandledOnly, fn (Builder $query) => $query->unhandled())
            ->latest()
            ->latest('id')
            ->paginate($perPage);

        $appPath = AuthUtils::getAppPath($account);

        $page->getCollection()->each->setRelation('account', $account);
        $page->getCollection()
            ->filter(fn (Notification $notification) => NotificationType::readsNotifiable($notification->type, $appPath))
            ->load(['notifiable' => fn (MorphTo $morphTo) => $morphTo->morphWith(NotificationType::getNotifiableRelations())]);

        return $page;
    }

    const NOT_MY_NOTIFICATION_MESSAGE = '내 알림만 읽을 수 있습니다.';

    // 이 계정(회원 User, 트레이너 Trainer)이 받은 알림이다
    public function isReceivedBy(Model $account): bool
    {
        return $this->account_type === $account->getMorphClass() && $this->account_id === $account->getKey();
    }

    // 알림 한 건 읽음 (회원, 트레이너가 같이 쓴다. 알림 카드를 누르거나 푸시를 열면 부른다). 이미 읽은 알림의 읽은 시각은 그대로다
    public function markAsRead(): void
    {
        if ($this->read_at === null) {
            $this->update(['read_at' => now()]);
        }
    }

    // 알림 화면 모두 읽음 (회원, 트레이너가 같이 쓴다). 이미 읽은 알림의 읽은 시각은 그대로다
    public static function readAllOf(Model $account): void
    {
        static::query()
            ->whereMorphedTo('account', $account)
            ->whereNull('read_at')
            ->update(['read_at' => now()]);
    }

    /*
     * 알림 화면 칩 개수, 오늘 개수, 읽지 않은 수 (회원, 트레이너 summary 가 같이 쓴다). 30일 안 알림으로 센다
     *   total_count: 칩 전체. 분류가 없는 종류도 들어간다
     *   category_counts: 분류마다 그 분류 종류의 수
     *   today_unread_count: 오늘 0시 이후 알림 가운데 읽지 않은 수. $category 가 오면 그 분류만 (오늘 제목 옆 개수, Figma 수정본 '날짜 구분 · 미확인 알림 수' 914:19893)
     *   unread_count: 읽지 않은 수 (홈 종 아이콘 점)
     */
    public static function getCounts(Model $account, ?string $category): array
    {
        $countsByType = static::query()
            ->whereMorphedTo('account', $account)
            ->recent()
            ->selectRaw('type, count(*) as total_count')
            ->selectRaw('sum(case when read_at is null then 1 else 0 end) as unread_count')
            ->selectRaw('sum(case when created_at >= ? and read_at is null then 1 else 0 end) as today_unread_count', [today()])
            ->groupBy('type')
            ->get();

        $categoryTypes = $category === null ? null : NotificationType::typesOf($category);
        $sumOf = fn (string $column, ?array $types = null) => (int) $countsByType
            ->when($types !== null, fn ($counts) => $counts->whereIn('type', $types))
            ->sum($column);

        return [
            'total_count' => $sumOf('total_count'),
            'category_counts' => collect(NotificationCategory::getValues())
                ->mapWithKeys(fn (string $categoryValue) => [$categoryValue => $sumOf('total_count', NotificationType::typesOf($categoryValue))])
                ->all(),
            'today_unread_count' => $sumOf('today_unread_count', $categoryTypes),
            'unread_count' => $sumOf('unread_count'),
        ];
    }

    private static function getKeepStartedAt()
    {
        return now()->subDays(self::KEEP_DAYS);
    }

    // 대표 알림이 가리키는 일 (문의, 상담, 수업, 휴회)
    public function subject()
    {
        return $this->morphTo();
    }

    // 답변·응답이 필요한데 아직 하지 않은 알림
    public function scopeUnhandled(Builder $query): void
    {
        $query->whereHasMorph('subject', [Inquiry::class, Consultation::class, Lesson::class, MembershipPause::class], function (Builder $subjectQuery, string $class) {
            match ($class) {
                Inquiry::class => $subjectQuery->whereNull('answered_at'),
                Consultation::class => $subjectQuery->where('status', ConsultationStatus::PENDING),
                Lesson::class => $subjectQuery->where('member_confirm_status', LessonConfirmStatus::DISPUTED),
                MembershipPause::class => $subjectQuery->where('status', MembershipPause::PENDING),
            };
        });
    }

    // TODO(처리할 일), DONE, DELETED. 처리할 것이 없는 알림은 null
    public function getHandleStatus(): ?string
    {
        if ($this->subject_type === null) {
            return null;
        }

        $subject = $this->subject;

        if (!$subject) {
            return 'DELETED';
        }

        $isTodo = match (true) {
            $subject instanceof Inquiry => $subject->answered_at === null,
            $subject instanceof Consultation => $subject->status === ConsultationStatus::PENDING,
            $subject instanceof Lesson => $subject->member_confirm_status === LessonConfirmStatus::DISPUTED,
            $subject instanceof MembershipPause => $subject->status === MembershipPause::PENDING,
            default => false,
        };

        return $isTodo ? 'TODO' : 'DONE';
    }

    // 받는 계정 (회원 User, 트레이너 Trainer)
    public function account()
    {
        return $this->morphTo();
    }

    // 알림이 가리키는 행 (Lesson, PtBooking, Conversation 등)
    public function notifiable()
    {
        return $this->morphTo();
    }
}
