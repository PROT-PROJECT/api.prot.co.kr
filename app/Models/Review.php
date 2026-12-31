<?php

namespace App\Models;

use App\Traits\FiltersByDays;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class Review extends BaseModel
{
    use FiltersByDays, HasFactory;

    const MAX_LENGTH = 500;

    const NOT_MY_REVIEW_MESSAGE = '내가 받은 리뷰만 관리할 수 있습니다.';

    const HIDDEN_BY_ADMIN_MESSAGE = '관리자가 비공개한 후기는 다시 공개할 수 없습니다.';

    const NOT_MY_WRITTEN_REVIEW_MESSAGE = '내가 쓴 리뷰만 지울 수 있습니다.';

    const MY_REVIEW_REPORT_MESSAGE = '내가 쓴 리뷰는 신고할 수 없습니다.';

    const ADMIN_TOGGLE_FIELDS = ['is_private'];

    protected $guarded = ['id'];

    protected $casts = [
    ];

    // 관리자가 공개 여부를 바꾸면(리뷰 수정, 목록 토글) 관리자 비공개 표시도 같이 바꾼다
    protected static function booted(): void
    {
        static::updating(function (Review $review) {
            if ($review->isDirty('is_private') && request()->is('api/admin/*')) {
                $review->hidden_by_admin = (int) $review->is_private;
            }
        });
    }

    public function scopePublic(Builder $query): void
    {
        $query->where($query->qualifyColumn('is_private'), 0);
    }

    public function scopeWhereTab(Builder $query, string $tab): void
    {
        match ($tab) {
            'waiting' => $query->whereNull($query->qualifyColumn('reply')),
            'replied' => $query->whereNotNull($query->qualifyColumn('reply')),
            'private' => $query->where($query->qualifyColumn('is_private'), 1),
        };
    }

    public function scopeReported(Builder $query): void
    {
        $query->whereHas('reports');
    }

    public function isWrittenBy(int $userId): bool
    {
        return $this->centerUser->user_id === $userId;
    }

    public function updateReply(?string $reply): void
    {
        $this->update([
            'reply' => $reply,
            'replied_at' => $reply === null ? null : now()->format('Y-m-d H:i:s'),
        ]);
    }

    public function center()
    {
        return $this->belongsTo(Center::class)->withTrashed();
    }

    public function reports()
    {
        return $this->hasMany(ReviewReport::class);
    }

    public function centerUser()
    {
        return $this->belongsTo(CenterUser::class)->withTrashed();
    }

    public function trainer()
    {
        return $this->belongsTo(Trainer::class)->withTrashed();
    }

    public function lesson()
    {
        return $this->belongsTo(Lesson::class);
    }
}
