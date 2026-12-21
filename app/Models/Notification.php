<?php

namespace App\Models;

use App\Enums\NotificationCategory;
use App\Enums\NotificationType;
use App\Utils\AuthUtils;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class Notification extends BaseModel
{
    use HasFactory, MassPrunable;

    const KEEP_DAYS = 30;

    const TITLE_MAX_LENGTH = 100;
    const MESSAGE_MAX_LENGTH = 500;

    protected $guarded = ['id'];

    protected $casts = [
    ];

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

    public static function getPageOf(Model $account, ?string $category, int $perPage): LengthAwarePaginator
    {
        $page = static::query()
            ->whereMorphedTo('account', $account)
            ->recent()
            ->when($category !== null, function (Builder $query) use ($category) {
                $query->ofCategory($category);
            })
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

    public function isReceivedBy(Model $account): bool
    {
        return $this->account_type === $account->getMorphClass() && $this->account_id === $account->getKey();
    }

    public function markAsRead(): void
    {
        if ($this->read_at === null) {
            $this->update(['read_at' => now()]);
        }
    }

    public static function readAllOf(Model $account): void
    {
        static::query()
            ->whereMorphedTo('account', $account)
            ->whereNull('read_at')
            ->update(['read_at' => now()]);
    }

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

    public function account()
    {
        return $this->morphTo();
    }

    public function notifiable()
    {
        return $this->morphTo();
    }
}
