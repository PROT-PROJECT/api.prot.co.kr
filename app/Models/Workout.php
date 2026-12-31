<?php

namespace App\Models;

use App\Enums\WorkoutStatus;
use App\Enums\WorkoutType;
use App\Traits\FiltersByDays;
use App\Traits\TracksPausedTime;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;

/*
 * 회원이 루틴을 따라 한 운동 기록. 상태 컬럼 없이 ended_at 이 비어 있으면 진행 중이다.
 * Figma 수정본(12-04)부터 홈 [운동 시작]은 루틴 없이(routine_id null) 운동 시간만 재기 시작하고, 나의 운동에서 루틴을 시작하면 그 운동에 루틴이 붙는다.
 * 끝낼 때 고른 운동 부위, 유형(WorkoutType 목록)은 types 에 남는다 (운동 기록 860:17030. 다른 루틴을 시작해 끝난 운동은 비어 있다)
 * 세트를 마칠 때마다 WorkoutSet 이 생기고, 루틴의 모든 세트에 기록이 생기거나 회원이 [운동 종료] 를 누르면 ended_at 을 채운다 (정해야할것 09-G)
 * 운동 시간은 일시정지한 시간을 뺀다. 멈춘 동안은 paused_at 을 채우고, 다시 시작하면 멈춘 시간을 paused_seconds 에 더한다 (TracksPausedTime)
 */
class Workout extends BaseModel
{
    use FiltersByDays, HasFactory, TracksPausedTime;

    protected $guarded = ['id'];

    protected $casts = [
        'types' => 'array',
    ];

    // 그날 시작한 운동
    public function scopeStartedOn(Builder $query, Carbon $date): void
    {
        $query->whereWithinDays('started_at', $date->toDateString(), $date->toDateString());
    }

    /*
     * 그 명부 행의 진행 중 운동을 마지막에 시작한 것부터 (루틴 시작의 이어서 할 운동, 홈 운동 카드의 진행 중 운동).
     * 오늘 시작했거나, 자정을 넘겨도 끝낼 수 있게 시작한 지 출석 자동 퇴장 시간(CheckIn::AUTO_CHECK_OUT_HOURS)이 지나지 않은 운동이다
     */
    public function scopeLatestInProgressToday(Builder $query, CenterUser $centerUser): void
    {
        $since = now()->subHours(CheckIn::AUTO_CHECK_OUT_HOURS)->format('Y-m-d H:i:s');

        $query->where($query->qualifyColumn('center_user_id'), $centerUser->id)
            ->whereNull($query->qualifyColumn('ended_at'))
            ->where(fn (Builder $recentQuery) => $recentQuery->startedOn(today())->orWhere($recentQuery->qualifyColumn('started_at'), '>', $since))
            ->latest('started_at')
            ->latest('id');
    }

    /*
     * 회원 홈 운동 카드의 진행 중 운동 (scopeLatestInProgressToday). 여러 개면 마지막에 시작한 운동이다.
     * 그보다 오래 끝내지 않은 운동은 루틴 시작이 이어 주지 않고 새 운동을 만들므로 보지 않는다
     */
    public static function findTodayInProgress(CenterUser $centerUser): ?self
    {
        return self::query()->latestInProgressToday($centerUser)->first();
    }

    // 오늘 시작해 끝낸 운동과, 자정을 넘겨 이어서 오늘 끝낸 운동
    public function scopeEndedToday(Builder $query): void
    {
        $since = today()->subHours(CheckIn::AUTO_CHECK_OUT_HOURS)->format('Y-m-d H:i:s');

        $query->whereNotNull($query->qualifyColumn('ended_at'))
            ->where(fn (Builder $todayQuery) => $todayQuery->startedOn(today())->orWhere(fn (Builder $overnightQuery) => $overnightQuery
                ->where($overnightQuery->qualifyColumn('ended_at'), '>=', today()->format('Y-m-d H:i:s'))
                ->where($overnightQuery->qualifyColumn('started_at'), '>', $since)));
    }

    // 운동 기록 화면에서 골라 보는 오늘 끝낸 운동 전부 (시작한 순서)
    public static function getTodayEnded(CenterUser $centerUser): Collection
    {
        return self::query()
            ->where('center_user_id', $centerUser->id)
            ->endedToday()
            ->orderBy('started_at')
            ->orderBy('id')
            ->get();
    }

    // 회원 홈 운동 카드 [기록 보기] 의 운동. 그 명부 행이 오늘 시작해 끝낸 운동 중 마지막에 끝낸 운동이다
    public static function findTodayLastEnded(CenterUser $centerUser): ?self
    {
        return self::query()
            ->where('center_user_id', $centerUser->id)
            ->endedToday()
            ->latest('ended_at')
            ->latest('id')
            ->first();
    }

    /*
     * 회원 홈 운동 카드 뱃지의 오늘 운동 상태. 그 명부 행이 오늘 시작한 운동만 본다.
     * 끝내지 않은 운동이 있으면 운동 중, 끝낸 운동만 있으면 운동 완료, 없으면 운동 전이다.
     * todayInProgressWorkout 은 findTodayInProgress, todayEndedWorkout 은 findTodayLastEnded 로 찾은 운동이다 (홈 운동 카드가 같이 쓴다)
     */
    public static function getTodayStatus(?self $todayInProgressWorkout, ?self $todayEndedWorkout): string
    {
        if ($todayInProgressWorkout !== null) {
            return WorkoutStatus::IN_PROGRESS;
        }

        return $todayEndedWorkout !== null ? WorkoutStatus::ENDED : WorkoutStatus::BEFORE;
    }

    // 루틴 진행 화면 값: 루틴(운동, 세트)과 완료한 세트
    public function loadProgress(): static
    {
        return $this->load([
            ...Routine::getDetailRelations('routine.'),
            'workoutSets' => fn ($workoutSetQuery) => $workoutSetQuery->orderBy('id'),
        ]);
    }

    // 지금 루틴의 세트 중 이 운동에 기록이 없는 세트 (트레이너가 운동 중에 루틴을 고쳐 더하거나 뺀 세트도 지금 루틴으로 센다)
    private function remainingRoutineSetQuery(): Builder
    {
        return RoutineSet::query()
            ->ofRoutine($this->routine_id)
            ->whereDoesntHave('workoutSets', fn ($workoutSetQuery) => $workoutSetQuery->where('workout_id', $this->id));
    }

    /*
     * 지금 루틴의 세트가 모두 기록됐으면(남은 세트가 없으면) 운동을 끝낸다. 끝냈으면 true.
     * 세트 완료와 트레이너 루틴 수정(기록 없는 세트를 빼서 남은 세트가 없어지는 경우)이 같이 부른다.
     * 부르는 쪽은 트랜잭션 안에서 이 운동 행을 lockForUpdate 로 잡고 다시 읽은 Workout 으로 부른다
     */
    public function endIfNoRemainingSet(): bool
    {
        // 루틴 없이 시작한 운동은 세트로 끝내지 않는다 ([운동 종료]로만 끝난다)
        if ($this->ended_at !== null || $this->routine_id === null) {
            return false;
        }

        if ($this->remainingRoutineSetQuery()->exists()) {
            return false;
        }

        $this->end();

        return true;
    }

    /*
     * 운동을 끝낸다. 멈춘 중이면 멈춘 시간을 먼저 더해서, 끝난 운동은 paused_at 이 늘 비어 있다.
     * 남은 세트가 없을 때(endIfNoRemainingSet)와 회원의 [운동 종료] 가 같이 부른다. 남은 세트는 기록 없이 둔다.
     * 출석의 퇴장은 여기서 남기지 않는다. 회원이 끝낸 운동만 컨트롤러가 운동 행 잠금을 푼 뒤 남긴다 (CenterUser::checkOutAfterWorkout)
     */
    public function end(): void
    {
        $this->resume();
        $this->update(['ended_at' => now()->format('Y-m-d H:i:s')]);
    }

    /*
     * 운동 기록 저장 (운동 기록 [운동 기록 저장]). 진행 중이면 끝내고, 고른 운동 부위, 유형을 Figma 목록 순서로 남긴다.
     * 루틴의 마지막 세트로 이미 끝난 운동도 부위, 유형을 남긴다. 부르는 쪽은 이 운동 행을 lockForUpdate 로 다시 읽은 Workout 으로 부른다.
     * 이 저장이 운동을 끝냈으면 true 다 (부르는 쪽이 끝낸 시각을 출석의 퇴장으로 남긴다, CenterUser::checkOutAfterWorkout)
     */
    public function record(array $types): bool
    {
        $hasEnded = $this->ended_at === null;

        if ($hasEnded) {
            $this->end();
        }

        $this->update(['types' => array_values(array_intersect(WorkoutType::getValues(), $types))]);

        return $hasEnded;
    }

    /*
     * 운동 시간(초). 시작부터 끝(진행 중이면 지금)까지에서 멈춘 시간을 뺀다.
     * 멈춘 중이면 멈춘 시각에서 시간이 서 있다. 홈 운동 카드와 루틴 진행이 이 값에서 1초씩 더해 그린다
     */
    public function getElapsedSeconds(): int
    {
        return $this->countElapsedSeconds();
    }

    // 지금 세트: 루틴의 세트를 운동 order, 세트 order 순으로 놓고 이 운동에 기록이 없는 첫 세트 id. 다 했거나 루틴 없이 시작한 운동이면 null
    public function getCurrentRoutineSetId(): ?int
    {
        if ($this->routine_id === null) {
            return null;
        }

        return $this->routine->getNextRoutineSetId($this->workoutSets->pluck('routine_set_id')->filter());
    }

    public function center()
    {
        return $this->belongsTo(Center::class)->withTrashed();
    }

    public function centerUser()
    {
        return $this->belongsTo(CenterUser::class)->withTrashed();
    }

    // 관리자가 루틴을 지워도 운동 기록에서 제목이 보인다
    public function routine()
    {
        return $this->belongsTo(Routine::class)->withTrashed();
    }

    public function workoutSets()
    {
        return $this->hasMany(WorkoutSet::class);
    }
}
