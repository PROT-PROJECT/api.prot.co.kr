<?php

namespace App\Models;

use App\Enums\LessonStatus;
use App\Enums\TrainerUserSource;
use App\Enums\UserStatus;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Query\Builder as QueryBuilder;

// 트레이너와 회원의 연결 (회원앱 등록한 트레이너, 트레이너의 회원 목록)
class TrainerUser extends BaseModel
{
    use HasFactory;

    // 신규: 트레이너와 이어진 날이 오늘 - 이 날 수 이후이고 그 트레이너와 완료한 수업이 없다
    const NEW_DAYS = 7;

    // 코칭 메모 최대 길이 (정해야할것 11-G)
    const COACHING_MEMO_MAX_LENGTH = 1000;

    protected $guarded = ['id'];

    protected $casts = [
    ];

    /*
     * 담당이 이어지는 연결. 유효한 PT 이용권, 예정·진행 중 수업, 대기 신청 중 하나가 있어야 한다. 트레이너 코드로 등록했고 이용권이 없던
     * 연결만 그것이 없어도 이어지는 것으로 본다 (담당이 바뀐 이용권, 대체 수업으로 생긴 연결은 끝난다). 코칭 메모 열람과 휴회 알림이 같이 쓴다
     */
    public function scopeWhereOngoing(Builder $query, bool $withCodeOnly = true): void
    {
        $same = fn (QueryBuilder $sub, string $table) => $sub->selectRaw('1')->from($table)
            ->whereColumn("{$table}.trainer_id", 'trainer_users.trainer_id')
            ->whereColumn("{$table}.center_user_id", 'trainer_users.center_user_id');

        $query->where(fn (Builder $ongoing) => $ongoing
            ->whereExists(fn (QueryBuilder $sub) => $same($sub, 'pt_tickets')->whereNull('pt_tickets.deleted_at')->whereNull('refunded_at')
                ->where('expired_on', '>=', today()->toDateString())
                ->whereRaw("(select count(*) from lessons where lessons.pt_ticket_id = pt_tickets.id and (lessons.status != 'CANCELED' or lessons.is_late_canceled = 1)) < pt_tickets.lesson_count"))
            ->orWhereExists(fn (QueryBuilder $sub) => $same($sub, 'lessons')->whereIn('lessons.status', [LessonStatus::SCHEDULED, LessonStatus::IN_PROGRESS]))
            ->orWhereExists(fn (QueryBuilder $sub) => $same($sub, 'pt_bookings')->where('pt_bookings.status', 'PENDING'))
            ->when($withCodeOnly, fn (Builder $any) => $any->orWhere(fn (Builder $registered) => $registered->where('trainer_users.source', TrainerUserSource::CODE)
                ->whereNotExists(fn (QueryBuilder $sub) => $same($sub, 'pt_tickets')->whereNull('pt_tickets.deleted_at')))));
    }

    // 다른 트레이너에게 넘어간 회원인지. 이 트레이너의 담당은 끝났고 다른 트레이너의 담당이 이어지고 있다
    public static function isHandedOver(int $trainerId, int $centerUserId): bool
    {
        $links = static::query()->where('center_user_id', $centerUserId);

        // 다른 트레이너를 코드로 등록만 해 둔 것은 넘긴 것으로 보지 않는다
        // 수업한 적이 있는 트레이너는 코드 등록만 남아 있어도 담당이 이어지는 것으로 보지 않는다 (담당 변경으로 이용권이 옮겨 간 경우)
        $hadLesson = Lesson::query()->where('trainer_id', $trainerId)->where('center_user_id', $centerUserId)->exists();

        return !(clone $links)->where('trainer_id', $trainerId)->whereOngoing(!$hadLesson)->exists()
            && $links->where('trainer_id', '!=', $trainerId)->whereOngoing(false)->exists();
    }

    /*
     * 트레이너 기준 UserStatus. EXPIRED, EXPIRING 은 대표 기준(CenterUser)과 같고 DORMANT 대신 NEW 를 본다
     *   NEW: 이어진 날이 오늘 - 7일 이후이고 그 트레이너와 이 회원의 COMPLETED 수업이 없다
     */
    public function getUserStatus(): string
    {
        if (!$this->centerUser->hasAlive()) {
            return UserStatus::EXPIRED;
        }

        if (!$this->centerUser->hasEndsAfterExpiring()) {
            return UserStatus::EXPIRING;
        }

        if ($this->isNew()) {
            return UserStatus::NEW;
        }

        return UserStatus::ACTIVE;
    }

    public function scopeWhereUserStatus(Builder $query, string $status): void
    {
        match ($status) {
            UserStatus::EXPIRED => $query->whereHas('centerUser', fn (Builder $centerUserQuery) => $centerUserQuery->whereAlive(false)),
            UserStatus::EXPIRING => $query->whereHas('centerUser', fn (Builder $centerUserQuery) => $centerUserQuery->whereAlive()->whereEndsAfterExpiring(false)),
            UserStatus::NEW => $query->whereHas('centerUser', fn (Builder $centerUserQuery) => $centerUserQuery->whereAlive()->whereEndsAfterExpiring())
                ->whereNew(),
            UserStatus::ACTIVE => $query->whereHas('centerUser', fn (Builder $centerUserQuery) => $centerUserQuery->whereAlive()->whereEndsAfterExpiring())
                ->whereNot(fn (Builder $notQuery) => $notQuery->whereNew()),
        };
    }

    // 목록에서 연결마다 상태를 계산하는 쿼리를 따로 보내지 않게 getUserStatus 가 쓰는 값을 같이 읽는다. 트레이너 기준은 휴면을 보지 않아 마지막 체크인은 읽지 않는다
    public function scopeWithUserStatusValues(Builder $query): void
    {
        $query->with(['centerUser' => fn ($centerUserQuery) => $centerUserQuery->withAliveValues()])
            ->withHasCompletedLesson();
    }

    // 신규 판단에 쓰는 완료 수업 여부를 연결마다 따로 묻지 않게 has_completed_lesson 으로 같이 읽는다 (07 요청 상세 회원 상태도 쓴다)
    public function scopeWithHasCompletedLesson(Builder $query): void
    {
        $query->addSelect(['has_completed_lesson' => $this->completedLessonQuery($query)->selectRaw('1')->limit(1)]);
    }

    /*
     * 트레이너 회원 목록과 회원 상세의 계산값을 같이 읽는다 (11).
     *   last_activity_at: 이 트레이너와 이 회원의 취소하지 않은 수업 중 오늘 23:59:59 까지의 가장 늦은 예정 시작 시각. 없으면 null (정해야할것 11-F)
     *   completed_lesson_count: 이 트레이너와 이 회원의 완료 수업 수. 회차 "11번째" 는 이 값 + 1 이다 (정해야할것 11-E)
     */
    public function scopeWithActivityValues(Builder $query): void
    {
        $query->addSelect([
            'last_activity_at' => $this->pairLessonQuery($query)
                ->where('lessons.status', '!=', LessonStatus::CANCELED)
                ->where('lessons.scheduled_started_at', '<=', today()->endOfDay()->format('Y-m-d H:i:s'))
                ->selectRaw('max(lessons.scheduled_started_at)'),
            'completed_lesson_count' => $this->completedLessonQuery($query)->selectRaw('count(*)'),
            'next_lesson_at' => $this->nextLessonQuery($query),
        ]);
    }

    // 일정순: 다음 수업이 가까운 회원부터, 예정 수업이 없는 회원은 맨 뒤에 이름순. MySQL 은 ORDER BY 식 안에서 별칭을 못 써 하위 쿼리를 다시 넣는다
    public function scopeOrderByNextLesson(Builder $query): void
    {
        $nextLesson = $this->nextLessonQuery($query);

        $query->orderByRaw("({$nextLesson->toSql()}) is null", $nextLesson->getBindings())
            ->orderBy($nextLesson)
            ->orderByName();
    }

    public function scopeOrderByName(Builder $query): void
    {
        $query->orderBy(CenterUser::query()->select('name')->whereColumn('center_users.id', $query->qualifyColumn('center_user_id')))
            ->orderByDesc($query->qualifyColumn('id'));
    }

    // 진행 중 수업(끝낼 때까지)과 끝나지 않은 예정 수업 가운데 가장 이른 시작 시각
    private function nextLessonQuery(Builder $query): QueryBuilder
    {
        return $this->pairLessonQuery($query)
            ->whereIn('lessons.status', Lesson::UNFINISHED_STATUSES)
            ->where(fn (QueryBuilder $lessons) => $lessons->where('lessons.status', LessonStatus::IN_PROGRESS)
                ->orWhere('lessons.scheduled_ended_at', '>', now()->format('Y-m-d H:i:s')))
            ->selectRaw('min(lessons.scheduled_started_at)');
    }

    // 그 트레이너의 그 센터 담당 회원 (트레이너앱 회원 목록, 대표 웹 트레이너의 회원 리스트). 명부 관계가 withTrashed 라 지운 명부 행은 따로 뺀다
    public function scopeWhereManagedBy(Builder $query, int $trainerId, int $centerId): void
    {
        $query->where($query->qualifyColumn('trainer_id'), $trainerId)
            ->whereHas('centerUser', fn (Builder $centerUserQuery) => $centerUserQuery
                ->where($centerUserQuery->qualifyColumn('center_id'), $centerId)
                ->whereNull($centerUserQuery->qualifyColumn('deleted_at')));
    }

    public function scopeWhereNew(Builder $query): void
    {
        $query->where($query->qualifyColumn('created_at'), '>=', self::getNewDate())
            ->whereNotExists($this->completedLessonQuery($query)->selectRaw('1'));
    }

    public function isNew(): bool
    {
        if (Carbon::parse($this->created_at)->lt(self::getNewDate())) {
            return false;
        }

        return !$this->hasCompletedLesson();
    }

    public function hasCompletedLesson(): bool
    {
        if (array_key_exists('has_completed_lesson', $this->attributes)) {
            return $this->has_completed_lesson !== null;
        }

        return $this->lessonQuery()->where('status', LessonStatus::COMPLETED)->exists();
    }

    // 몇 번째 수업인지 (회원 상세 "11번째"). 목록과 상세는 withActivityValues 로 읽은 값을 쓴다
    public function getLessonNumber(): int
    {
        $completedLessonCount = array_key_exists('completed_lesson_count', $this->attributes)
            ? (int) $this->completed_lesson_count
            : $this->lessonQuery()->where('status', LessonStatus::COMPLETED)->count();

        return $completedLessonCount + 1;
    }

    /*
     * 오늘의 PT 카드: 이 트레이너와 이 회원의 오늘 진행 중 수업, 없으면 오늘 예약 시간이 끝나지 않은 가장 이른 예정 수업. 없으면 null. 진행 중 수업의 부위가 일지에 있어 같이 읽는다
     * 예약 시간이 끝나도록 시작하지 않은 수업은 지난 수업 기록에서 다뤄서 넣지 않는다 (홈 다음 수업과 같은 기준). 넣으면 그날 다음 수업을 회원 상세에서 시작할 수 없다
     */
    public function getTodayLesson(): ?Lesson
    {
        return $this->lessonQuery()->with('journal')->where('status', LessonStatus::IN_PROGRESS)->scheduledOn(today()->toDateString())->first()
            ?? $this->lessonQuery()->with('journal')->upcoming()->scheduledOn(today()->toDateString())->first();
    }

    public static function getNewDate(): Carbon
    {
        return today()->subDays(self::NEW_DAYS);
    }

    // 이 트레이너와 이 회원의 수업. 연결 행에 수업을 가리키는 칸이 없어 관계 대신 두 칸으로 찾는 쿼리다
    public function lessonQuery(): Builder
    {
        return Lesson::query()
            ->where('trainer_id', $this->trainer_id)
            ->where('center_user_id', $this->center_user_id);
    }

    // 바깥 쿼리의 연결 행과 같은 트레이너, 같은 회원의 수업
    private function pairLessonQuery(Builder $query): QueryBuilder
    {
        return Lesson::query()
            ->whereColumn('lessons.trainer_id', $query->qualifyColumn('trainer_id'))
            ->whereColumn('lessons.center_user_id', $query->qualifyColumn('center_user_id'))
            ->toBase();
    }

    // 바깥 쿼리의 연결 행과 같은 트레이너, 같은 회원의 완료 수업
    private function completedLessonQuery(Builder $query): QueryBuilder
    {
        return $this->pairLessonQuery($query)->where('lessons.status', LessonStatus::COMPLETED);
    }

    public function trainer()
    {
        return $this->belongsTo(Trainer::class)->withTrashed();
    }

    public function centerUser()
    {
        return $this->belongsTo(CenterUser::class)->withTrashed();
    }
}
