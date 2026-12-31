<?php

namespace App\Models;

use App\Enums\LessonConfirmStatus;
use App\Enums\LessonRecordStatus;
use App\Enums\NotificationType;
use App\Enums\LessonSatisfaction;
use App\Enums\LessonStatus;
use App\Enums\SatisfactionKeyword;
use App\Services\Notifier;
use App\Traits\FiltersByDays;
use App\Traits\HasScheduledTime;
use App\Traits\TracksPausedTime;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Collection;

class Lesson extends BaseModel
{
    use FiltersByDays, HasFactory, HasScheduledTime, TracksPausedTime;

    const MEMO_MAX_LENGTH = 300;

    const NOT_MY_LESSON_MESSAGE = '본인 수업이 아닙니다.';

    const NOT_IN_PROGRESS_MESSAGE = '진행 중인 수업이 아닙니다.';

    const NOT_COMPLETED_SATISFACTION_MESSAGE = '끝난 수업에만 만족도를 남길 수 있어요.';

    const UNFINISHED_STATUSES = [LessonStatus::SCHEDULED, LessonStatus::IN_PROGRESS];

    const LATE_CANCEL_HOURS = 24;

    protected $guarded = ['id'];

    // 대표만 보는 의견은 트레이너나 공개 응답에 섞이지 않게 모델 직렬화에서 뺀다
    protected $hidden = ['satisfaction_opinion'];

    protected $attributes = [
        'is_late_canceled' => 0,
        'paused_seconds' => 0,
    ];

    protected $casts = [
    ];

    protected static function booted(): void
    {
        // 수업이 끝나면 (타이머 종료, 진행 확인, 관리자) 회원에게 확인을 요청하고, 끝난 수업이 아니게 되면 요청을 지운다
        static::updating(function (Lesson $lesson) {
            if (!$lesson->isDirty('status')) {
                return;
            }

            if ($lesson->status !== LessonStatus::COMPLETED) {
                $lesson->member_confirm_status = null;
                $lesson->member_confirm_requested_at = null;
                $lesson->member_confirm_due_at = null;
                $lesson->member_confirm_resolved_at = null;

                return;
            }

            // 앱과 연결되지 않은 회원은 답할 사람이 없어 요청하지 않고 바로 차감한다
            if ($lesson->centerUser->user_id === null) {
                return;
            }

            $lesson->member_confirm_status = LessonConfirmStatus::PENDING;
            $lesson->member_confirm_requested_at = now()->format('Y-m-d H:i:s');
            // 자동 완료 기한은 수업일지가 회원에게 도착한 때부터다. 아직 보내지 않았으면 비워 두고 보낼 때 정한다 (LessonJournal)
            $isJournalSent = $lesson->journal()->whereNotNull('written_at')->exists();
            $lesson->member_confirm_due_at = $isJournalSent ? $lesson->newConfirmDueAt() : null;
        });

        static::updated(function (Lesson $lesson) {
            if ($lesson->wasChanged('member_confirm_status') && $lesson->member_confirm_status === LessonConfirmStatus::PENDING) {
                Notifier::send([$lesson->centerUser->user], NotificationType::LESSON_CONFIRM_REQUESTED, $lesson->trainer->name, 'PT 수업을 받으셨나요? 확인해 주세요', $lesson);
            }
        });
    }

    // 마감은 정할 때의 기한으로 잡는다. 대표가 기한을 바꿔도 이미 정한 수업은 그대로다
    public function newConfirmDueAt(): string
    {
        return now()->addHours($this->center->lesson_confirm_hours ?? 24)->format('Y-m-d H:i:s');
    }

    // 회원에게 차감으로 보여 주는 수업: 마감 뒤 취소, 노쇼, 그리고 확인 대기와 보류가 아닌 끝난 수업. 예약 가능 횟수는 usesTicket 이 따로 센다
    public function scopeDeducted(Builder $query): void
    {
        $query->where(fn (Builder $deductedQuery) => $deductedQuery
            ->where($deductedQuery->qualifyColumn('is_late_canceled'), 1)
            ->orWhere(fn (Builder $completedQuery) => $completedQuery
                ->where($completedQuery->qualifyColumn('status'), LessonStatus::COMPLETED)
                ->where(fn (Builder $confirmQuery) => $confirmQuery
                    ->whereNull($confirmQuery->qualifyColumn('member_confirm_status'))
                    ->orWhereIn($confirmQuery->qualifyColumn('member_confirm_status'), [LessonConfirmStatus::CONFIRMED, LessonConfirmStatus::AUTO_CONFIRMED]))));
    }

    public function isTakenBy(User $user): bool
    {
        return $this->centerUser->user_id === $user->id;
    }

    public static function satisfiedUserCountQuery(): Builder
    {
        return static::query()
            ->join('center_users', 'center_users.id', '=', 'lessons.center_user_id')
            ->where('lessons.status', LessonStatus::COMPLETED)
            ->where('lessons.satisfaction', LessonSatisfaction::LIKE)
            ->whereNotNull('center_users.user_id')
            ->selectRaw('count(distinct center_users.user_id) as satisfied_user_count');
    }

    public function syncKeywords(array $keywords): void
    {
        $this->keywords()->whereNotIn('keyword', $keywords)->delete();

        $savedKeywords = $this->keywords()->pluck('keyword');

        collect($keywords)
            ->diff($savedKeywords)
            ->each(fn (string $keyword) => $this->keywords()->create(['keyword' => $keyword]));
    }

    public function getKeywordValues(): array
    {
        $savedKeywords = $this->keywords()->pluck('keyword');

        return collect(SatisfactionKeyword::getValues())
            ->filter(fn (string $keyword) => $savedKeywords->contains($keyword))
            ->values()
            ->all();
    }

    public function getDurationMinutes(): ?int
    {
        if ($this->started_at === null || $this->ended_at === null) {
            return null;
        }

        return intdiv($this->getElapsedSeconds(), 60);
    }

    public function getElapsedSeconds(): ?int
    {
        return $this->started_at === null ? null : $this->countElapsedSeconds();
    }

    public function loadTrainerDetail(): static
    {
        return $this->load([
            'centerUser',
            'ptTicket',
            'journal' => fn ($journalQuery) => $journalQuery->withCount('drafts'),
            ...Routine::getDetailRelations('journal.routine.'),
            ...LessonJournal::getExerciseRelations('journal.'),
        ]);
    }

    public function hasJournalExercises(Collection $exerciseIds): bool
    {
        $uniqueExerciseIds = $exerciseIds->map(fn ($exerciseId) => (int) $exerciseId)->unique();

        return LessonJournalExercise::query()
            ->whereKey($uniqueExerciseIds)
            ->whereHas('lessonJournal', fn (Builder $journalQuery) => $journalQuery->where('lesson_id', $this->id))
            ->count() === $uniqueExerciseIds->count();
    }

    public function scopeUpcoming(Builder $query): void
    {
        $query->where($query->qualifyColumn('status'), LessonStatus::SCHEDULED)
            ->where($query->qualifyColumn('scheduled_ended_at'), '>', now())
            ->orderBy($query->qualifyColumn('scheduled_started_at'))
            ->orderBy($query->qualifyColumn('id'));
    }

    public function scopeNotCanceled(Builder $query): void
    {
        $query->where($query->qualifyColumn('status'), '!=', LessonStatus::CANCELED);
    }

    public function scopeUsesTicket(Builder $query): void
    {
        $query->where(fn (Builder $usedQuery) => $usedQuery
            ->where($usedQuery->qualifyColumn('status'), '!=', LessonStatus::CANCELED)
            ->orWhere($usedQuery->qualifyColumn('is_late_canceled'), 1));
    }

    public function usesTicket(): bool
    {
        return $this->status !== LessonStatus::CANCELED || (int) $this->is_late_canceled === 1;
    }

    public function scopeExceptMoving(Builder $query, ?PtBooking $movingBooking): void
    {
        if ($movingBooking) {
            $query->where(fn (Builder $exceptQuery) => $exceptQuery
                ->whereNull($exceptQuery->qualifyColumn('pt_booking_id'))
                ->orWhere($exceptQuery->qualifyColumn('pt_booking_id'), '!=', $movingBooking->id));
        }
    }

    public function isStartMissed(): bool
    {
        return $this->status === LessonStatus::SCHEDULED && Carbon::parse($this->scheduled_ended_at)->lte(now());
    }

    public static function lockForLessonNotice(Lesson $lesson, bool $locksCenter = false): Lesson
    {
        Trainer::query()->whereKey($lesson->trainer_id)->sharedLock()->first();
        CenterUser::withTrashed()->whereKey($lesson->center_user_id)->lockForUpdate()->first();

        // 정산 마감과 겹치지 않게 지점 줄을 잠근다. 마감과 같이 수업보다 먼저 잡는다
        if ($locksCenter) {
            Center::withTrashed()->whereKey($lesson->center_id)->lockForUpdate()->first();
        }

        return self::query()->lockForUpdate()->findOrFail($lesson->id);
    }

    // 알림에 쓰는 예정 시각
    public function getScheduledLabel(): string
    {
        return Carbon::parse($this->scheduled_started_at)->format('n월 j일 H:i');
    }

    // 수업이 취소되거나 시각이 바뀐 것을 회원(앱 연동)과 트레이너에게 알린다
    public function notifyChanged(string $type, string $message): void
    {
        Notifier::send([$this->centerUser->user], $type, $this->trainer->name, $message, $this);
        Notifier::send([$this->trainer], $type, $this->centerUser->name, $message, $this);
    }

    // 정산을 마감해 확정한 수업. 마감 직후의 값을 읽게 잠금 읽기를 한다
    public function isSettled(): bool
    {
        return DB::table('settlement_items')->where('lesson_id', $this->id)->sharedLock()->first() !== null;
    }

    const START_MISSED_MESSAGE = '예약 시간이 지난 수업은 시작할 수 없습니다. 지난 수업 기록에서 일지를 작성해주세요.';

    const NOT_CONFIRMABLE_MESSAGE = '진행을 확인할 수 있는 지난 수업이 아닙니다.';

    public function scopeNeedingRecord(Builder $query): void
    {
        $query->where(fn (Builder $recordQuery) => $recordQuery
            ->where(fn (Builder $missedQuery) => $missedQuery
                ->where($missedQuery->qualifyColumn('status'), LessonStatus::SCHEDULED)
                ->where($missedQuery->qualifyColumn('scheduled_ended_at'), '<=', now()))
            ->orWhere(fn (Builder $unsavedQuery) => $unsavedQuery
                ->where($unsavedQuery->qualifyColumn('status'), LessonStatus::COMPLETED)
                ->whereDoesntHave('journal', fn (Builder $journalQuery) => $journalQuery->whereNotNull('saved_at'))));
    }

    public function getRecordStatus(): string
    {
        if ($this->status === LessonStatus::SCHEDULED) {
            return LessonRecordStatus::UNCONFIRMED;
        }

        return $this->journal !== null && $this->journal->drafts_count > 0 ? LessonRecordStatus::DRAFTED : LessonRecordStatus::UNWRITTEN;
    }

    public function canConfirmRecord(): bool
    {
        if ($this->isStartMissed()) {
            return true;
        }

        return $this->status === LessonStatus::COMPLETED && $this->confirmed_at !== null && ($this->journal === null || $this->journal->written_at === null);
    }

    public function isLateCancelNow(): bool
    {
        return now()->gte(Carbon::parse($this->scheduled_started_at)->subHours(self::LATE_CANCEL_HOURS));
    }

    const IN_PROGRESS_EXISTS_MESSAGE = '진행 중인 수업을 먼저 종료해주세요.';

    const OVERLAPPING_MESSAGE = '같은 시간에 다른 수업이 있습니다.';

    private static function inProgressQueryOf(int $trainerId): Builder
    {
        return self::query()
            ->where('trainer_id', $trainerId)
            ->where('status', LessonStatus::IN_PROGRESS)
            ->whereHas('center', fn (Builder $centerQuery) => $centerQuery->whereUsable());
    }

    public static function findInProgressOf(int $trainerId): ?self
    {
        return self::inProgressQueryOf($trainerId)->first();
    }

    public function getInProgressExistsMessageFor(Lesson $startingLesson): string
    {
        return $this->center_id === $startingLesson->center_id
            ? self::IN_PROGRESS_EXISTS_MESSAGE
            : "{$this->center->name}에서 진행 중인 수업을 먼저 종료해주세요.";
    }

    public static function hasInProgressOf(int $trainerId, ?int $exceptLessonId = null): bool
    {
        return self::inProgressQueryOf($trainerId)
            ->when($exceptLessonId !== null, fn (Builder $query) => $query->whereKeyNot($exceptLessonId))
            ->exists();
    }

    public static function hasOverlappingOf(int $trainerId, string $startedAt, string $endedAt, ?int $exceptLessonId = null): bool
    {
        return self::query()
            ->where('trainer_id', $trainerId)
            ->where('status', '!=', LessonStatus::CANCELED)
            ->when($exceptLessonId !== null, fn (Builder $query) => $query->whereKeyNot($exceptLessonId))
            ->overlapping($startedAt, $endedAt)
            ->exists();
    }

    public function scopeUnfinished(Builder $query): void
    {
        $query->whereIn($query->qualifyColumn('status'), self::UNFINISHED_STATUSES);
    }

    public function scopeWhereStatusChip(Builder $query, string $status): void
    {
        if ($status === LessonStatus::SCHEDULED) {
            $query->unfinished();

            return;
        }

        $query->where($query->qualifyColumn('status'), $status);
    }

    public function scopeScheduledOn(Builder $query, string $date): void
    {
        $query->whereWithinDays('scheduled_started_at', $date, $date);
    }

    public function center()
    {
        return $this->belongsTo(Center::class)->withTrashed();
    }

    public function centerUser()
    {
        return $this->belongsTo(CenterUser::class)->withTrashed();
    }

    public function trainer()
    {
        return $this->belongsTo(Trainer::class)->withTrashed();
    }

    public function ptTicket()
    {
        return $this->belongsTo(PtTicket::class)->withTrashed();
    }

    public function ptBooking()
    {
        return $this->belongsTo(PtBooking::class);
    }

    public function journal()
    {
        return $this->hasOne(LessonJournal::class);
    }

    public function review()
    {
        return $this->hasOne(Review::class);
    }

    public function keywords()
    {
        return $this->hasMany(LessonKeyword::class);
    }

    public function notifications()
    {
        return $this->morphMany(Notification::class, 'notifiable');
    }
}
