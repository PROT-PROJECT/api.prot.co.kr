<?php

namespace App\Models;

use App\Traits\FiltersByDays;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;

/*
 * 답글 대기, 답글 완료는 저장하지 않고 reply 로 센다
 */
class Review extends BaseModel
{
    use FiltersByDays, HasFactory;

    // 후기, 답글 최대 길이 (12 후기 입력칸, 리뷰 관리 REPLY_MAX_LENGTH)
    const MAX_LENGTH = 500;

    const NOT_MY_REVIEW_MESSAGE = '내가 받은 리뷰만 관리할 수 있습니다.';

    const HIDDEN_BY_ADMIN_MESSAGE = '관리자가 비공개한 후기는 다시 공개할 수 없습니다.';

    const NOT_MY_WRITTEN_REVIEW_MESSAGE = '내가 쓴 리뷰만 지울 수 있습니다.';

    const MY_REVIEW_REPORT_MESSAGE = '내가 쓴 리뷰는 신고할 수 없습니다.';

    // 관리자 리뷰 목록의 나만 보기 (06 Review ADMIN). 글과 답글은 관리자 리뷰 수정에서 바꾼다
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

    // 리뷰 관리 분류 탭 (답글 대기, 답글 완료, 나만보기). 전체는 탭 값을 보내지 않는다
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

    // 로그인한 회원 계정이 쓴 리뷰인지. 헬스장을 바꾼 뒤에도 내 명부 행(어느 센터든)이 쓴 리뷰면 내 리뷰다
    public function isWrittenBy(int $userId): bool
    {
        return $this->centerUser->user_id === $userId;
    }

    // 답글을 달거나 고친다. 답글을 단 시각은 마지막으로 고친 시각이다. null 이면 답글을 지워 답글 대기로 돌아간다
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

    // 쓴 회원. 탈퇴했거나 명부에서 지운 회원의 리뷰도 이름이 보인다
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
