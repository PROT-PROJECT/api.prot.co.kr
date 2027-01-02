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

/*
 * 회원 문의와 대표 답변 (14). 회원이 앱에서 이어진 명부 행이 있는 센터에 접수하고 그 센터 대표가 한 번 답변한다 (정해야할것 14-A, 14-C).
 * 답변 상태(InquiryStatus)는 저장하지 않고 answered_at 으로 계산한다 (getStatus, 상태 스코프)
 */
class Inquiry extends BaseModel implements HasMedia
{
    use FiltersByDays, HasAdminAssignee, HasFactory, UseMedia;

    // 제목, 내용, 답변 최대 길이. 화면에 최대 길이가 없어 설계 값으로 둔다
    const TITLE_MAX_LENGTH = 50;
    const DESCRIPTION_MAX_LENGTH = 1000;
    const ANSWER_MAX_LENGTH = 1000;

    // 첨부 사진 최대 수 (문의/건의 사진 첨부 "0/3")
    const MAX_PHOTO_COUNT = 3;

    const NOT_MY_CENTER_SHOW_MESSAGE = '자기 센터 문의만 볼 수 있습니다.';

    const NOT_MY_CENTER_ANSWER_MESSAGE = '자기 센터 문의만 답변할 수 있습니다.';

    const ALREADY_ANSWERED_MESSAGE = '이미 답변한 문의입니다.';

    // 문의 답변 알림의 안내 문구 (15 알림 종류 표의 기본 문구). 제목은 센터 이름이다
    const ANSWERED_NOTIFICATION_MESSAGE = '문의에 답변이 등록됐어요';

    protected $collection = 'photo_imgs';

    protected $guarded = ['id'];

    protected $casts = [
    ];

    // 첨부 사진 (문의/건의 사진 첨부, 대표 문의 상세의 첨부)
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

    /*
     * 그 시각에 미응답이던 문의 (14 응답 대기 건수 기준의 시각 T 기준 값, 03 대시보드 KPI). 그 시각까지 접수했고 답변 시각이 없거나 그 시각 뒤다.
     * 대표 답변은 한 번이고 답변 시각을 바꾸지 않아 지난 시각의 값을 다시 셀 수 있다 (관리자가 답변을 비우거나 다시 채우면 그 문의의 지난 값은 바뀐다)
     */
    public function scopePendingAt(Builder $query, Carbon $at): void
    {
        $time = $at->format('Y-m-d H:i:s');

        $query->where($query->qualifyColumn('created_at'), '<=', $time)
            ->where(fn (Builder $answeredQuery) => $answeredQuery
                ->whereNull($answeredQuery->qualifyColumn('answered_at'))
                ->orWhere($answeredQuery->qualifyColumn('answered_at'), '>', $time));
    }

    /*
     * 센터의 응답 대기 문의 수 (14 응답 대기 건수 기준). $at 이 없으면 지금 값(대표 문의 건수의 pending_count), 있으면 그 시각 기준 값이다.
     * 센터로만 걸러 익명 문의, 명부에서 지운 회원의 문의도 센다. 상담 신청(05)의 대기 건은 넣지 않는다 (정해야할것 14-D)
     */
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

    // 그 회원 계정이 접수한 문의. 지금 센터만이 아니라 이어진 모든 명부 행의 문의이고, 대표가 명부에서 지운 행의 문의도 든다 (centerUser 관계가 withTrashed 다)
    public function scopeWhereWrittenBy(Builder $query, User $user): void
    {
        $query->whereHas('centerUser', fn (Builder $centerUserQuery) => $centerUserQuery->where('user_id', $user->id));
    }

    /*
     * 목록 거르기 (대표 목록의 미응답 칩, 관리자 목록). 답변 상태(status), 유형(type), 익명 여부(is_anonymous), 제목과 내용 검색어(word)다.
     * 값이 없는 조건은 걸지 않는다
     */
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

    // 대표가 명부에서 지운 회원의 문의도 대표 패널에 이름이 보이고 회원 문의내역에서 빠지지 않는다
    public function centerUser()
    {
        return $this->belongsTo(CenterUser::class)->withTrashed();
    }
}
