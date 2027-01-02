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

/*
 * PT 수업 1회.
 * 수업 시간은 일시정지한 시간을 뺀다. 멈춘 동안은 paused_at 을 채우고, 다시 시작하면 멈춘 시간을 paused_seconds 에 더한다 (회원 운동 Workout 과 같은 TracksPausedTime, 정해야할것 확정된 것 08-D)
 */
class Lesson extends BaseModel
{
    use FiltersByDays, HasFactory, HasScheduledTime, TracksPausedTime;

    // 수업 메모 최대 길이 (LessonMemoInput MEMO_MAX_LENGTH)
    const MEMO_MAX_LENGTH = 300;

    // 로그인한 트레이너의 지금 센터 수업이 아니거나 로그인한 회원의 지금 센터 수업이 아닐 때 (08)
    const NOT_MY_LESSON_MESSAGE = '본인 수업이 아닙니다.';

    const NOT_IN_PROGRESS_MESSAGE = '진행 중인 수업이 아닙니다.';

    // 회원 수업 만족도 응답 (회원앱 수업 만족도 화면). 끝난 수업에만 응답한다
    const NOT_COMPLETED_SATISFACTION_MESSAGE = '끝난 수업에만 만족도를 남길 수 있어요.';

    // 끝나지 않은 수업의 상태 (예정, 진행 중). 쿼리는 scopeUnfinished 로, 읽어 둔 상태는 이 목록으로 본다
    const UNFINISHED_STATUSES = [LessonStatus::SCHEDULED, LessonStatus::IN_PROGRESS];

    // 회원이 승인된 예약을 수업 시작 이 시간 안에 취소하면 늦은 취소다 (예약확정 시트 'PT시작 24시간 이내 취소 시 불이익', 정해야할것 07-17)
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

    /*
     * 트레이너마다 수업에 만족한 회원 수를 세는 쿼리 (select 이름 satisfied_user_count). 부르는 곳이 트레이너 조건(lessons.trainer_id)을 붙인다.
     * 좋아요로 응답한 수업의 명부 행을 회원 계정(user_id)으로 묶어 센다. 다른 센터 명부 행으로 응답해도 같은 계정이면 한 명이고,
     * 탈퇴했거나 명부에서 지운 회원의 응답도 센다 (명부 표를 바로 잇는다).
     * 끝난 수업만 센다. 관리자가 끝난 수업을 취소, 예정, 진행 중으로 되돌려도 응답 칸은 남지만 회원은 그 응답을 바꿀 수 없다
     */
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

    /*
     * 수업 시간(초). 시작부터 끝(진행 중이면 지금)까지에서 멈춘 시간을 뺀다. 시작하지 않았으면 null.
     * 멈춘 중이면 멈춘 시각에서 시간이 서 있다. 트레이너앱 수업 진행 중의 수업 시간이 이 값에서 1초씩 더해 그린다 (회원 운동 시간 Workout::getElapsedSeconds 와 같다)
     */
    public function getElapsedSeconds(): ?int
    {
        return $this->started_at === null ? null : $this->countElapsedSeconds();
    }

    /*
     * 트레이너 수업 상세(수업 진행 중, 일지 작성, 수정, 확인)와 수업 시작, 세트 완료, 메모, 종료, 일지 작성완료 응답의 값을 싣는다.
     * 회원 명부 행, 이용권, 일지(임시저장 수), 수업에 쓴 루틴(운동, 세트), 일지 운동 행(운동, 기록한 세트)이다
     */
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

    /*
     * 보낸 운동 행 id 가 모두 이 수업 일지의 운동 행이다 (작성완료, 임시저장). 같은 id 는 하나로 센다.
     * 일지가 없으면(관리자가 지운 수업) 빈 목록만 맞아서, 일지를 다시 만들기 전에 확인할 수 있다
     */
    public function hasJournalExercises(Collection $exerciseIds): bool
    {
        $uniqueExerciseIds = $exerciseIds->map(fn ($exerciseId) => (int) $exerciseId)->unique();

        return LessonJournalExercise::query()
            ->whereKey($uniqueExerciseIds)
            ->whereHas('lessonJournal', fn (Builder $journalQuery) => $journalQuery->where('lesson_id', $this->id))
            ->count() === $uniqueExerciseIds->count();
    }

    // 아직 끝나지 않은 예정 수업, 가까운 것부터 (알림 화면 다가오는 일정)
    public function scopeUpcoming(Builder $query): void
    {
        $query->where($query->qualifyColumn('status'), LessonStatus::SCHEDULED)
            ->where($query->qualifyColumn('scheduled_ended_at'), '>', now())
            ->orderBy($query->qualifyColumn('scheduled_started_at'))
            ->orderBy($query->qualifyColumn('id'));
    }

    // 취소하지 않은 수업 (08 회원, 트레이너 수업 목록은 취소한 수업을 늘 뺀다. 늦은 취소도 취소한 수업이라 목록에서 빠진다)
    public function scopeNotCanceled(Builder $query): void
    {
        $query->where($query->qualifyColumn('status'), '!=', LessonStatus::CANCELED);
    }

    /*
     * 이용권 횟수를 쓴 수업: 취소하지 않은 수업(예정, 진행 중, 완료)과 늦게 취소한 수업 (정해야할것 07-17).
     * 이용권 진행 횟수, 남은 횟수, 다음 수업 회차가 이 기준으로 센다. 제때 취소한 수업, 환불과 관리자가 취소한 수업은 횟수를 돌려준다
     */
    public function scopeUsesTicket(Builder $query): void
    {
        $query->where(fn (Builder $usedQuery) => $usedQuery
            ->where($usedQuery->qualifyColumn('status'), '!=', LessonStatus::CANCELED)
            ->orWhere($usedQuery->qualifyColumn('is_late_canceled'), 1));
    }

    // 이 수업이 이용권 횟수를 쓰는지 (scopeUsesTicket 과 같은 기준). 관리자 수정이 횟수를 돌려주거나 다시 쓰는 때를 본다
    public function usesTicket(): bool
    {
        return $this->status !== LessonStatus::CANCELED || (int) $this->is_late_canceled === 1;
    }

    // 시간을 바꾸는 신청으로 생긴 수업을 뺀다 (07 예약 변경의 바쁜 시간, 회원 겹침 확인). 대표가 등록한 수업은 신청이 비어 있어 남는다
    public function scopeExceptMoving(Builder $query, ?PtBooking $movingBooking): void
    {
        if ($movingBooking) {
            $query->where(fn (Builder $exceptQuery) => $exceptQuery
                ->whereNull($exceptQuery->qualifyColumn('pt_booking_id'))
                ->orWhere($exceptQuery->qualifyColumn('pt_booking_id'), '!=', $movingBooking->id));
        }
    }

    // 예약 시간이 끝나도록 시작하지 않은 예정 수업 (트레이너앱 홈 오늘의 일정 '일지 작성' 표시). 끝나는 시각이 지금과 같거나 지났다 (다가오는 일정 scopeUpcoming 의 반대)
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

    /*
     * 지난 수업 기록 목록 (Figma 수정본 1005:7633 "시간이 지난 예약 중 일지가 남은 수업"). 예약 시간이 끝나도록 시작하지 않은 예정 수업(isStartMissed 와 같은 기준)과,
     * 끝났는데 일지를 저장하지 않은 수업(일지가 없거나 saved_at 이 빈 수업)이다. 취소한 수업과 진행 중 수업은 들지 않는다
     */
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

    // 지난 수업 기록 목록의 상태 (LessonRecordStatus). 목록에 드는 수업(scopeNeedingRecord)에 쓰고, 임시저장 수(journal.drafts_count)를 실어 부른다
    public function getRecordStatus(): string
    {
        if ($this->status === LessonStatus::SCHEDULED) {
            return LessonRecordStatus::UNCONFIRMED;
        }

        return $this->journal !== null && $this->journal->drafts_count > 0 ? LessonRecordStatus::DRAFTED : LessonRecordStatus::UNWRITTEN;
    }

    /*
     * 진행 확인(실제 수업 시간)을 받을 수 있는 수업. 예약 시간이 끝나도록 시작하지 않은 수업이거나,
     * 진행 확인으로 끝낸 수업의 일지를 아직 회원에게 보내지 않았을 때다 (수업 일지 작성 화면의 실제 수업 시간 [수정]). 일지(journal)를 실어 부른다
     */
    public function canConfirmRecord(): bool
    {
        if ($this->isStartMissed()) {
            return true;
        }

        return $this->status === LessonStatus::COMPLETED && $this->confirmed_at !== null && ($this->journal === null || $this->journal->written_at === null);
    }

    // 지금 취소하면 늦은 취소인지. 예정 시작 24시간 전 그 시각부터 늦은 취소다 (24시간 이내에 24시간 정각을 넣는다)
    public function isLateCancelNow(): bool
    {
        return now()->gte(Carbon::parse($this->scheduled_started_at)->subHours(self::LATE_CANCEL_HOURS));
    }

    const IN_PROGRESS_EXISTS_MESSAGE = '진행 중인 수업을 먼저 종료해주세요.';

    const OVERLAPPING_MESSAGE = '같은 시간에 다른 수업이 있습니다.';

    // 이 트레이너의 진행 중 수업 쿼리. 센터 상관없이 하나다 (트레이너는 같은 시각에 두 센터에 있을 수 없다).
    // 이용요금 결제가 끝난 센터의 수업은 트레이너가 그 센터를 고를 수 없어 끝내지 못하므로 다른 센터의 수업을 막지 않게 뺀다
    private static function inProgressQueryOf(int $trainerId): Builder
    {
        return self::query()
            ->where('trainer_id', $trainerId)
            ->where('status', LessonStatus::IN_PROGRESS)
            ->whereHas('center', fn (Builder $centerQuery) => $centerQuery->whereUsable());
    }

    // 이 트레이너의 진행 중 수업. 트레이너 수업 시작이 거절 문구에 어느 센터 수업인지 넣으려고 읽는다
    public static function findInProgressOf(int $trainerId): ?self
    {
        return self::inProgressQueryOf($trainerId)->first();
    }

    // 이 진행 중 수업 때문에 $startingLesson 을 시작할 수 없을 때 문구. 다른 센터 수업이면 지금 센터 홈에 나오지 않아 그 센터 이름을 붙인다
    public function getInProgressExistsMessageFor(Lesson $startingLesson): string
    {
        return $this->center_id === $startingLesson->center_id
            ? self::IN_PROGRESS_EXISTS_MESSAGE
            : "{$this->center->name}에서 진행 중인 수업을 먼저 종료해주세요.";
    }

    // 이 트레이너에게 (이 수업 말고) 진행 중 수업이 있다. 관리자 수업 수정이 본다
    public static function hasInProgressOf(int $trainerId, ?int $exceptLessonId = null): bool
    {
        return self::inProgressQueryOf($trainerId)
            ->when($exceptLessonId !== null, fn (Builder $query) => $query->whereKeyNot($exceptLessonId))
            ->exists();
    }

    // 이 트레이너의 취소하지 않은 수업 가운데 이 시각과 겹치는 것이 있다 (다른 센터 수업 포함). 트레이너 예약 수락과 관리자 수업 수정이 본다
    public static function hasOverlappingOf(int $trainerId, string $startedAt, string $endedAt, ?int $exceptLessonId = null): bool
    {
        return self::query()
            ->where('trainer_id', $trainerId)
            ->where('status', '!=', LessonStatus::CANCELED)
            ->when($exceptLessonId !== null, fn (Builder $query) => $query->whereKeyNot($exceptLessonId))
            ->overlapping($startedAt, $endedAt)
            ->exists();
    }

    /*
     * 끝나지 않은 수업 (예정, 진행 중). 대표 회원 삭제, 트레이너 퇴사와 소속 삭제, 담당 트레이너 바꾸기는 이 수업이 있으면 막는다 (정해야할것 11-L).
     * 진행 중 수업도 넣는다. 그 수업의 회원을 지우거나 소속을 빼면 트레이너가 지금 센터로 그 수업을 끝낼 수 없다
     */
    public function scopeUnfinished(Builder $query): void
    {
        $query->whereIn($query->qualifyColumn('status'), self::UNFINISHED_STATUSES);
    }

    // 목록의 상태 칩 (08 마이피티, 전체 일정). 예정은 진행 중 수업을 같이 보여 주고(끝나지 않은 수업), 완료는 완료한 수업만이다
    public function scopeWhereStatusChip(Builder $query, string $status): void
    {
        if ($status === LessonStatus::SCHEDULED) {
            $query->unfinished();

            return;
        }

        $query->where($query->qualifyColumn('status'), $status);
    }

    // 예정 시작 시각이 그 날짜인 수업 (전체 일정 날짜 칸). $date 는 'Y-m-d' 다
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

    // 이 수업을 만든 예약 신청 (07 수락). 대표, 관리자가 만든 수업은 비어 있다
    public function ptBooking()
    {
        return $this->belongsTo(PtBooking::class);
    }

    // 이 수업의 수업일지 (08). 수업을 시작하면 생기고, 진행 중 수업의 루틴은 일지의 routine_id 다
    public function journal()
    {
        return $this->hasOne(LessonJournal::class);
    }

    // 이 수업의 후기 (06). 수업 하나에 후기 하나다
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
