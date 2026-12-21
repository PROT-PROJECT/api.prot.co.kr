<?php

namespace App\Models;

use App\Enums\CenterTrainerStatus;
use App\Enums\NoticeAudience;
use App\Enums\NoticeStatus;
use App\Enums\NoticeType;
use App\Enums\NotificationType;
use App\Jobs\SendNotification;
use App\Services\Notifier;
use App\Traits\FiltersByDays;
use App\Traits\UseMedia;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Spatie\MediaLibrary\HasMedia;

class Notice extends BaseModel implements HasMedia
{
    use FiltersByDays, HasFactory, SoftDeletes, UseMedia;

    const TITLE_MAX_LENGTH = 20;

    const MAX_IMG_COUNT = 5;

    const MAX_BANNER_COUNT = 3;

    const NOT_VIEWABLE_MESSAGE = '볼 수 없는 게시글입니다.';

    const PAST_SCHEDULE_MESSAGE = '예약 시각은 지금 이후여야 합니다.';

    const BANNER_LIMIT_MESSAGE = '상단 배너는 최대 ' . self::MAX_BANNER_COUNT . '개까지 노출할 수 있습니다.';

    const PUBLISHED_NOTIFICATIONS = [
        NoticeType::NOTICE => [NotificationType::NOTICE_PUBLISHED, '새 공지가 등록됐어요'],
        NoticeType::EVENT => [NotificationType::EVENT_PUBLISHED, '새 이벤트가 등록됐어요'],
    ];

    protected $collection = 'imgs';

    protected $guarded = ['id'];

    protected $casts = [
        'audiences' => 'array',
    ];

    public function registerMediaCollections(): void
    {
        $this->addOptimizedMediaCollection('imgs');
    }

    public function imgs()
    {
        $this->collection = 'imgs';
        return $this;
    }

    public function getStatus(): string
    {
        if ($this->published_at === null) {
            return NoticeStatus::DRAFT;
        }

        if (Carbon::parse($this->published_at)->gt(now())) {
            return NoticeStatus::SCHEDULED;
        }

        if ($this->ended_on !== null && Carbon::parse($this->ended_on)->lt(today())) {
            return NoticeStatus::ENDED;
        }

        return NoticeStatus::PUBLISHED;
    }

    public function scopeDraft(Builder $query): void
    {
        $query->whereNull($query->qualifyColumn('published_at'));
    }

    public function scopeScheduled(Builder $query): void
    {
        $query->where($query->qualifyColumn('published_at'), '>', now()->format('Y-m-d H:i:s'));
    }

    public function scopePublished(Builder $query): void
    {
        $query->where($query->qualifyColumn('published_at'), '<=', now()->format('Y-m-d H:i:s'))
            ->where(fn (Builder $endedQuery) => $endedQuery
                ->whereNull($endedQuery->qualifyColumn('ended_on'))
                ->orWhere($endedQuery->qualifyColumn('ended_on'), '>=', today()->toDateString()));
    }

    public function scopeEnded(Builder $query): void
    {
        $query->where($query->qualifyColumn('published_at'), '<=', now()->format('Y-m-d H:i:s'))
            ->where($query->qualifyColumn('ended_on'), '<', today()->toDateString());
    }

    public function scopeWhereStatus(Builder $query, string $status): void
    {
        match ($status) {
            NoticeStatus::DRAFT => $query->draft(),
            NoticeStatus::SCHEDULED => $query->scheduled(),
            NoticeStatus::PUBLISHED => $query->published(),
            NoticeStatus::ENDED => $query->ended(),
        };
    }

    public function scopeWhereAudienceIn(Builder $query, array $audiences): void
    {
        if ($audiences === []) {
            $query->whereRaw('0 = 1');

            return;
        }

        $query->where(function (Builder $audienceQuery) use ($audiences) {
            foreach ($audiences as $audience) {
                $audienceQuery->orWhereJsonContains($audienceQuery->qualifyColumn('audiences'), $audience);
            }
        });
    }

    public function scopeVisibleIn(Builder $query, int $centerId, array $audiences): void
    {
        $query->where($query->qualifyColumn('center_id'), $centerId)
            ->published()
            ->whereAudienceIn($audiences);
    }

    public function scopeFilterBy(Builder $query, array $filters): void
    {
        $query
            ->when(filled($filters['type'] ?? null), function (Builder $typeQuery) use ($filters) {
                $typeQuery->where($typeQuery->qualifyColumn('type'), $filters['type']);
            })
            ->when(filled($filters['status'] ?? null), function (Builder $statusQuery) use ($filters) {
                $statusQuery->whereStatus($filters['status']);
            })
            ->when(filled($filters['is_banner'] ?? null), function (Builder $bannerQuery) use ($filters) {
                $bannerQuery->where($bannerQuery->qualifyColumn('is_banner'), filter_var($filters['is_banner'], FILTER_VALIDATE_BOOLEAN) ? 1 : 0);
            })
            ->when(filled($filters['word'] ?? null), function (Builder $wordQuery) use ($filters) {
                $wordQuery->where($wordQuery->qualifyColumn('title'), 'like', '%' . $filters['word'] . '%');
            });
    }

    public static function getUserAudiences(CenterUser $centerUser): array
    {
        return [
            NoticeAudience::ALL,
            ...($centerUser->ptTickets()->alive()->exists() ? [NoticeAudience::PT] : []),
            ...($centerUser->memberships()->alive()->exists() ? [NoticeAudience::MEMBERSHIP] : []),
        ];
    }

    public static function saveFrom(self $notice, array $data): self|string
    {
        if ($data['status'] === NoticeStatus::SCHEDULED && Carbon::parse($data['published_at'])->lte(now())) {
            return self::PAST_SCHEDULE_MESSAGE;
        }

        return DB::transaction(function () use ($notice, $data) {
            Center::withTrashed()->whereKey($notice->center_id)->lockForUpdate()->firstOrFail();

            $savingNotice = $notice->exists ? static::query()->lockForUpdate()->findOrFail($notice->id) : $notice;

            $savingNotice->fill([
                'type' => $data['type'],
                'title' => $data['title'],
                'description' => $data['description'] ?? null,
                'published_at' => $savingNotice->resolvePublishedAt($data['status'], $data['published_at'] ?? null),
                'started_on' => self::toDateString($data['started_on'] ?? null),
                'ended_on' => self::toDateString($data['ended_on'] ?? null),
                'is_banner' => filter_var($data['is_banner'], FILTER_VALIDATE_BOOLEAN) ? 1 : 0,
                'is_push' => filter_var($data['is_push'], FILTER_VALIDATE_BOOLEAN) ? 1 : 0,
                'audiences' => array_values($data['audiences']),
            ]);

            if ($savingNotice->isCountedBanner() && $savingNotice->countOtherBanners() >= self::MAX_BANNER_COUNT) {
                return self::BANNER_LIMIT_MESSAGE;
            }

            $savingNotice->save();

            $savingNotice->imgs()->syncMedia($data['imgs'] ?? null);

            $savingNotice->pushIfPublished();

            return $savingNotice;
        });
    }

    public function pushIfPublished(): void
    {
        DB::transaction(function () {
            $isClaimed = static::query()
                ->whereKey($this->id)
                ->wherePushWaiting()
                ->whereCenterUsable()
                ->when(SendNotification::isQuietTime(now()), fn (Builder $query) => $query->where('type', '!=', NoticeType::EVENT))
                ->update(['pushed_at' => now()->format('Y-m-d H:i:s')]) > 0;

            if (!$isClaimed) {
                return;
            }

            $notice = static::query()->findOrFail($this->id);
            [$type, $message] = self::PUBLISHED_NOTIFICATIONS[$notice->type];

            Notifier::send($notice->getRecipients(), $type, $notice->title, $message, $notice);
        });
    }

    public function scopeWherePushWaiting(Builder $query): void
    {
        $query->where('is_push', 1)->whereNull('pushed_at')->published();
    }

    public function scopeWhereCenterUsable(Builder $query): void
    {
        $query->whereHas('center', fn (Builder $centerQuery) => $centerQuery->whereUsable());
    }

    public static function skipMissedPushes(int $centerId): void
    {
        static::query()
            ->where('center_id', $centerId)
            ->wherePushWaiting()
            ->update(['pushed_at' => now()->format('Y-m-d H:i:s')]);
    }

    public function getRecipients(): Collection
    {
        $audiences = $this->audiences;
        $hasUserAudience = array_intersect($audiences, NoticeAudience::getUserValues()) !== [];

        $users = !$hasUserAudience ? collect() : User::query()
            ->where('center_id', $this->center_id)
            ->whereHas('centerUsers', function (Builder $centerUserQuery) use ($audiences) {
                $centerUserQuery->where($centerUserQuery->qualifyColumn('center_id'), $this->center_id)
                    ->when(!in_array(NoticeAudience::ALL, $audiences, true), fn (Builder $aliveQuery) => $aliveQuery->where(fn (Builder $ticketQuery) => $ticketQuery
                        ->when(in_array(NoticeAudience::PT, $audiences, true), fn (Builder $ptQuery) => $ptQuery->orWhereHas('ptTickets', fn (Builder $ptTicketQuery) => $ptTicketQuery->alive()))
                        ->when(in_array(NoticeAudience::MEMBERSHIP, $audiences, true), fn (Builder $membershipQuery) => $membershipQuery->orWhereHas('memberships', fn (Builder $aliveMembershipQuery) => $aliveMembershipQuery->alive()))));
            })
            ->get();

        $trainers = !in_array(NoticeAudience::TRAINER, $audiences, true) ? collect() : Trainer::query()
            ->where('center_id', $this->center_id)
            ->whereHas('centerTrainers', fn (Builder $centerTrainerQuery) => $centerTrainerQuery
                ->where($centerTrainerQuery->qualifyColumn('center_id'), $this->center_id)
                ->where($centerTrainerQuery->qualifyColumn('status'), '!=', CenterTrainerStatus::RESIGNED))
            ->get();

        return collect([...$users, ...$trainers]);
    }

    private function resolvePublishedAt(string $status, ?string $scheduledAt): ?string
    {
        $isPublishedBefore = $this->exists && $this->published_at !== null && Carbon::parse($this->published_at)->lte(now());

        return match ($status) {
            NoticeStatus::PUBLISHED => $isPublishedBefore ? $this->published_at : now()->format('Y-m-d H:i:s'),
            NoticeStatus::SCHEDULED => Carbon::parse($scheduledAt)->format('Y-m-d H:i:s'),
            NoticeStatus::DRAFT => null,
        };
    }

    private function isCountedBanner(): bool
    {
        return $this->is_banner && in_array($this->getStatus(), [NoticeStatus::PUBLISHED, NoticeStatus::SCHEDULED], true);
    }

    private function countOtherBanners(): int
    {
        return static::query()
            ->where('center_id', $this->center_id)
            ->where('is_banner', 1)
            ->where(fn (Builder $statusQuery) => $statusQuery->published()->orWhere(fn (Builder $scheduledQuery) => $scheduledQuery->scheduled()))
            ->when($this->exists, fn (Builder $otherQuery) => $otherQuery->whereKeyNot($this->id))
            ->count();
    }

    private static function toDateString(?string $date): ?string
    {
        return $date === null ? null : Carbon::parse($date)->toDateString();
    }

    public function center()
    {
        return $this->belongsTo(Center::class)->withTrashed();
    }

    public function owner()
    {
        return $this->belongsTo(Owner::class)->withTrashed();
    }

    public function views()
    {
        return $this->hasMany(NoticeView::class);
    }
}
