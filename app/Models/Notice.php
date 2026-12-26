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

/*
 * 공지, 이벤트 (13). 대표가 센터 글로 쓰고 회원, 트레이너는 게시중 글만 읽는다.
 * 게시 상태(NoticeStatus)는 저장하지 않고 published_at, ended_on 과 지금 시각으로 계산한다 (getStatus, 상태 스코프)
 */
class Notice extends BaseModel implements HasMedia
{
    use FiltersByDays, HasFactory, SoftDeletes, UseMedia;

    // 제목 최대 길이 (작성 화면 "0/20", 정해야할것 13-E)
    const TITLE_MAX_LENGTH = 20;

    // 첨부 이미지 최대 수 (작성 화면 "이미지(0/5)")
    const MAX_IMG_COUNT = 5;

    // 센터마다 임시저장과 종료를 뺀 상단 배너 글 최대 수 ("목록 맨 위에 노출(최대 3개)", 정해야할것 13-D)
    const MAX_BANNER_COUNT = 3;

    // 회원, 트레이너가 다른 센터 글, 게시중이 아닌 글, 노출 대상이 아닌 글을 열 때
    const NOT_VIEWABLE_MESSAGE = '볼 수 없는 게시글입니다.';

    const PAST_SCHEDULE_MESSAGE = '예약 시각은 지금 이후여야 합니다.';

    const BANNER_LIMIT_MESSAGE = '상단 배너는 최대 ' . self::MAX_BANNER_COUNT . '개까지 노출할 수 있습니다.';

    // 글 분류마다 게시 알림 종류와 안내 문구 (15 알림 종류 표. 이벤트 문구는 공지 문구를 따른 기본 문구다)
    const PUBLISHED_NOTIFICATIONS = [
        NoticeType::NOTICE => [NotificationType::NOTICE_PUBLISHED, '새 공지가 등록됐어요'],
        NoticeType::EVENT => [NotificationType::EVENT_PUBLISHED, '새 이벤트가 등록됐어요'],
    ];

    protected $collection = 'imgs';

    protected $guarded = ['id'];

    protected $casts = [
        // 노출 대상 NoticeAudience 값 배열
        'audiences' => 'array',
    ];

    // 첨부 이미지 (작성 화면 이미지 추가, 게시글 "공지 이미지" 자리)
    public function registerMediaCollections(): void
    {
        $this->addOptimizedMediaCollection('imgs');
    }

    public function imgs()
    {
        $this->collection = 'imgs';
        return $this;
    }

    /*
     * 게시 상태. published_at 이 비었으면 임시저장, 지금보다 뒤면 예약, ended_on 이 오늘보다 앞이면 종료, 나머지는 게시중이다.
     * ended_on 당일은 23:59:59 까지 게시중이다 (정해야할것 13-B). 상태 스코프와 같은 기준이다
     */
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

    // 게시 상태로 거르기 (대표 목록 분류 탭과 상태, 관리자 목록)
    public function scopeWhereStatus(Builder $query, string $status): void
    {
        match ($status) {
            NoticeStatus::DRAFT => $query->draft(),
            NoticeStatus::SCHEDULED => $query->scheduled(),
            NoticeStatus::PUBLISHED => $query->published(),
            NoticeStatus::ENDED => $query->ended(),
        };
    }

    /*
     * 노출 대상 가운데 하나라도 고른 글. JSON 배열 포함을 orWhere 로 묶는다 (Laravel 10 은 SQLite 에서도 json_each 로 된다).
     * 대상이 비어 있으면 조건이 빠져 모든 글이 나오므로 아무 글도 고르지 않는다
     */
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

    // 그 센터의 게시중 글 가운데 노출 대상이 맞는 글 (회원, 트레이너 소식 목록과 상세, 조회수)
    public function scopeVisibleIn(Builder $query, int $centerId, array $audiences): void
    {
        $query->where($query->qualifyColumn('center_id'), $centerId)
            ->published()
            ->whereAudienceIn($audiences);
    }

    /*
     * 목록 거르기 (회원, 트레이너 소식, 대표 목록, 관리자 목록). 분류(type), 게시 상태(status), 상단 배너(is_banner), 제목 검색어(word)다.
     * 값이 없는 조건은 걸지 않는다
     */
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

    /*
     * 회원(명부 행)이 보는 노출 대상 (정해야할것 13-C). 전체 회원은 늘 보고, PT 회원만은 살아 있는 PT 이용권이, 정기권 회원만은 살아 있는 회원권이 있을 때 본다 (00 살아 있는 기준).
     * 볼 때의 이용권, 회원권으로 판단한다
     */
    public static function getUserAudiences(CenterUser $centerUser): array
    {
        return [
            NoticeAudience::ALL,
            ...($centerUser->ptTickets()->alive()->exists() ? [NoticeAudience::PT] : []),
            ...($centerUser->memberships()->alive()->exists() ? [NoticeAudience::MEMBERSHIP] : []),
        ];
    }

    /*
     * 대표 작성, 수정과 관리자 수정이 같이 쓰는 저장 (13 상태 흐름, 정해야할것 13-A, 13-D, 13-G). 저장하지 않은 $notice 를 넘기면 새 글이다 (센터, 작성자를 채워 넘긴다).
     * 게시 상태(status)로 게시 시각을 정한다: 게시중은 지금(지금 게시된 글을 고칠 때는 그대로), 예약은 고른 시각(지금 이후), 임시저장은 비운다.
     * 상단 배너 수는 센터 행을 잡고 센 뒤 저장한다. 같은 센터 배너 글 저장이 동시에 와도 3개를 넘지 않게 하고, 잠그는 순서는 센터, 공지다.
     * 저장한 글이 게시중이고 푸시 알림 발송을 켰으면 노출 대상에게 게시 알림을 보낸다 (커밋 뒤에 보낸다).
     * 저장하지 못하면 그 문구를, 저장했으면 저장한 글을 돌려준다
     */
    public static function saveFrom(self $notice, array $data): self|string
    {
        if ($data['status'] === NoticeStatus::SCHEDULED && Carbon::parse($data['published_at'])->lte(now())) {
            return self::PAST_SCHEDULE_MESSAGE;
        }

        return DB::transaction(function () use ($notice, $data) {
            // 관리자는 지운 센터의 글도 고칠 수 있어 지운 센터 행도 잡는다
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

            // 작성 화면이 늘 첨부 이미지 전체를 보내 빠진 키는 빈 목록이다 (FormData 는 빈 배열을 보내지 못한다)
            $savingNotice->imgs()->syncMedia($data['imgs'] ?? null);

            $savingNotice->pushIfPublished();

            return $savingNotice;
        });
    }

    /*
     * 푸시 알림 발송을 켠 글이 게시중이면 노출 대상에게 게시 알림을 한 번 보낸다 (13 알림을 만드는 사건, 정해야할것 13-G).
     * 대표, 관리자 저장 직후와 예약 작업(notices:push)이 부른다. 이 모델에 읽어 둔 값은 쓰지 않는다: 작업이 글을 읽은 뒤 대표 수정이 먼저 커밋될 수 있다.
     * 지우지 않았고 푸시를 켰고 게시중이고 보낸 시각이 비었고 이용할 수 있는 센터의 행만 DB 의 지금 값으로 골라 보낸 시각을 채우고, 바뀐 행이 있을 때만 보낸다.
     * 그래서 저장 직후와 예약 작업이 겹치거나 게시한 글을 다시 고쳐도 두 번 가지 않는다.
     * 밤(21시 ~ 8시)에는 이벤트를 고르지 않는다. 보낸 시각이 빈 채로 남아 매분 도는 예약 작업이 아침 8시에 보낸다 (광고성 정보, 사용자 지시 12-14)
     * 보낸 시각을 채운 행은 커밋까지 다른 수정이 기다리므로, 그 행을 다시 읽은 분류, 제목, 노출 대상으로 받는 사람과 문구를 정한다
     */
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
            // 센터 행은 커밋 뒤에 읽는다 (이 트랜잭션은 그 글 행만 잡는다)
            DB::afterCommit(fn () => Notifier::sendToOwner($notice->center, NotificationType::OWNER_NOTICE_PUBLISHED, "{$notice->title} 게시가 완료되었습니다.", $notice->center->name));
        });
    }

    // 푸시를 켰고 게시중인데 게시 알림을 아직 보내지 않은 글
    public function scopeWherePushWaiting(Builder $query): void
    {
        $query->where('is_push', 1)->whereNull('pushed_at')->published();
    }

    // 이용요금을 결제해 지금 이용할 수 있는 센터의 글 (Center::isUsable)
    public function scopeWhereCenterUsable(Builder $query): void
    {
        $query->whereHas('center', fn (Builder $centerQuery) => $centerQuery->whereUsable());
    }

    /*
     * 센터를 이용할 수 없는 동안 게시 시각이 지난 글을 게시 알림을 보낸 것으로 남긴다. 이용할 수 없던 센터가 다시 이용하게 될 때 부른다 (SubscriptionBilling).
     * 남기지 않으면 다시 이용하는 날 지난 공지의 푸시가 한꺼번에 간다
     */
    public static function skipMissedPushes(int $centerId): void
    {
        static::query()
            ->where('center_id', $centerId)
            ->wherePushWaiting()
            ->update(['pushed_at' => now()->format('Y-m-d H:i:s')]);
    }

    /*
     * 게시 알림을 받는 계정 (13 알림을 만드는 사건). 이 센터를 저장된 지금 센터(center_id, 마지막으로 고른 센터)로 둔 계정 가운데 노출 대상에 맞는 사람이다.
     * 요청이 아니라 게시 시각에 고르므로 화면이 보낸 센터(00 공통 규칙 지금 센터)는 보지 않는다
     *   회원(User): 이 센터 명부 행과 이어진 회원. 전체 회원이면 모두, 아니면 살아 있는 PT 이용권(PT 회원만)이나 회원권(정기권 회원만)이 있는 회원
     *   트레이너(Trainer): 이 센터 소속이 퇴사가 아닌 트레이너 (Trainer::canUseCenter 로 이 센터를 쓸 수 있는 트레이너)
     * 탈퇴한 계정과 지운 명부 행은 빠지고, 여러 대상에 겹쳐도 한 사람은 한 번이다. 회원과 트레이너는 id 가 겹쳐 계정 모델로 돌려준다
     */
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

    // 게시 상태(status)로 정한 게시 시각. 게시중은 지금(지금 게시된 글을 고칠 때는 그대로), 예약은 고른 시각, 임시저장은 비운다
    private function resolvePublishedAt(string $status, ?string $scheduledAt): ?string
    {
        $isPublishedBefore = $this->exists && $this->published_at !== null && Carbon::parse($this->published_at)->lte(now());

        return match ($status) {
            NoticeStatus::PUBLISHED => $isPublishedBefore ? $this->published_at : now()->format('Y-m-d H:i:s'),
            NoticeStatus::SCHEDULED => Carbon::parse($scheduledAt)->format('Y-m-d H:i:s'),
            NoticeStatus::DRAFT => null,
        };
    }

    // 상단 배너 수에 드는 글: 배너이고 임시저장과 종료가 아니다 (정해야할것 13-D)
    private function isCountedBanner(): bool
    {
        return $this->is_banner && in_array($this->getStatus(), [NoticeStatus::PUBLISHED, NoticeStatus::SCHEDULED], true);
    }

    // 이 센터의 다른 배너 글 가운데 임시저장과 종료를 뺀 글 수. 수정할 때는 그 글 자신을 세지 않는다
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

    // 작성한 대표. 탈퇴(관리자 soft delete)한 대표도 이름이 보인다 (정해야할것 16-11)
    public function owner()
    {
        return $this->belongsTo(Owner::class)->withTrashed();
    }

    public function views()
    {
        return $this->hasMany(NoticeView::class);
    }
}
