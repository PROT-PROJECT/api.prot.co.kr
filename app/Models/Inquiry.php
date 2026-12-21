<?php

namespace App\Models;

use App\Enums\AdminAccessTarget;
use App\Enums\InquiryStatus;
use App\Traits\FiltersByDays;
use App\Traits\HasAdminAssignee;
use App\Traits\UseMedia;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Spatie\MediaLibrary\HasMedia;

class Inquiry extends BaseModel implements HasMedia
{
    use FiltersByDays, HasAdminAssignee, HasFactory, UseMedia;

    const TITLE_MAX_LENGTH = 50;
    const DESCRIPTION_MAX_LENGTH = 1000;
    const ANSWER_MAX_LENGTH = 1000;

    const MAX_PHOTO_COUNT = 3;

    const NOT_MY_CENTER_SHOW_MESSAGE = '자기 센터 문의만 볼 수 있습니다.';

    const NOT_MY_CENTER_ANSWER_MESSAGE = '자기 센터 문의만 답변할 수 있습니다.';

    const ALREADY_ANSWERED_MESSAGE = '이미 답변한 문의입니다.';

    const ANSWERED_NOTIFICATION_MESSAGE = '문의에 답변이 등록됐어요';

    protected $collection = 'photo_imgs';

    protected $guarded = ['id'];

    protected $casts = [
    ];

    public function registerMediaCollections(): void
    {
        $this->addOptimizedMediaCollection('photo_imgs');
    }

    public function photoImgs()
    {
        $this->collection = 'photo_imgs';
        return $this;
    }

    public function isOpenCase(): bool
    {
        return $this->answered_at === null;
    }

    public function getClosedCaseAssignMessage(): string
    {
        return self::ALREADY_ANSWERED_MESSAGE;
    }

    public function getAdminAccessTarget(): string
    {
        return AdminAccessTarget::INQUIRY;
    }

    public function getStatus(): string
    {
        return $this->answered_at === null ? InquiryStatus::PENDING : InquiryStatus::ANSWERED;
    }

    public function scopePending(Builder $query): void
    {
        $query->whereNull($query->qualifyColumn('answered_at'));
    }

    public function scopeAnswered(Builder $query): void
    {
        $query->whereNotNull($query->qualifyColumn('answered_at'));
    }

    public function scopeWhereStatus(Builder $query, string $status): void
    {
        match ($status) {
            InquiryStatus::PENDING => $query->pending(),
            InquiryStatus::ANSWERED => $query->answered(),
        };
    }

    public function scopePendingAt(Builder $query, Carbon $at): void
    {
        $time = $at->format('Y-m-d H:i:s');

        $query->where($query->qualifyColumn('created_at'), '<=', $time)
            ->where(fn (Builder $answeredQuery) => $answeredQuery
                ->whereNull($answeredQuery->qualifyColumn('answered_at'))
                ->orWhere($answeredQuery->qualifyColumn('answered_at'), '>', $time));
    }

    public static function countPendingOf(int $centerId, ?Carbon $at = null): int
    {
        return static::query()
            ->where('center_id', $centerId)
            ->when(
                $at === null,
                fn (Builder $pendingQuery) => $pendingQuery->pending(),
                fn (Builder $pendingAtQuery) => $pendingAtQuery->pendingAt($at)
            )
            ->count();
    }

    public function scopeWhereWrittenBy(Builder $query, User $user): void
    {
        $query->whereHas('centerUser', fn (Builder $centerUserQuery) => $centerUserQuery->where('user_id', $user->id));
    }

    public function scopeFilterBy(Builder $query, array $filters): void
    {
        $query
            ->when(filled($filters['status'] ?? null), fn (Builder $statusQuery) => $statusQuery->whereStatus($filters['status']))
            ->when(filled($filters['type'] ?? null), fn (Builder $typeQuery) => $typeQuery->where($typeQuery->qualifyColumn('type'), $filters['type']))
            ->when(filled($filters['is_anonymous'] ?? null), fn (Builder $anonymousQuery) => $anonymousQuery
                ->where($anonymousQuery->qualifyColumn('is_anonymous'), filter_var($filters['is_anonymous'], FILTER_VALIDATE_BOOLEAN) ? 1 : 0))
            ->when(filled($filters['word'] ?? null), fn (Builder $wordQuery) => $wordQuery->where(fn (Builder $columnQuery) => $columnQuery
                ->where($columnQuery->qualifyColumn('title'), 'like', '%' . $filters['word'] . '%')
                ->orWhere($columnQuery->qualifyColumn('description'), 'like', '%' . $filters['word'] . '%')));
    }

    public function center()
    {
        return $this->belongsTo(Center::class)->withTrashed();
    }

    public function centerUser()
    {
        return $this->belongsTo(CenterUser::class)->withTrashed();
    }
}
