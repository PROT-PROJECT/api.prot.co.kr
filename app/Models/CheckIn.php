<?php

namespace App\Models;

use App\Enums\WorkoutType;
use App\Services\AttendanceReward;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;

/*
 * 출석. 상태 컬럼 없이 퇴장 시각으로 입장, 퇴장을 나눈다. 다른 모델이 참조하지 않아 soft delete 를 쓰지 않는다
 * 퇴장은 회원이 운동을 끝낸 시각으로 남는다 (CenterUser::checkOutAfterWorkout, 사용자 결정 12-15). 운동을 끝내지 않은 출석은 입장 6시간 뒤 명령이 채우고
 * 자동 퇴장(is_auto_checked_out 1)으로 남긴다. 운동을 끝내 남은 퇴장과 관리자가 넣거나 고친 퇴장은 0 이다
 */
class CheckIn extends BaseModel
{
    use HasFactory;

    protected $guarded = ['id'];

    protected $casts = [
    ];

    public ?AttendanceReward $reward = null;

    const AUTO_CHECK_OUT_HOURS = 6;

    // 퇴장한 뒤 이 시간 안에 운동을 다시 시작하면 퇴장을 지워 그 방문을 이어간다 (canResume, 사용자 결정 12-15)
    const RESUME_MINUTES = 30;

    // 입장한 뒤 이 시간이 지나 끝낸 운동은 퇴장으로 남기지 않는다. 끝내지 않고 둔 운동을 며칠 뒤 끝내도 며칠 머문 출석이 되지 않게 한다 (canCheckOutAfter)
    const MAX_STAY_HOURS = 12;

    // 살아 있는 회원권이나 PT 이용권이 없어 체크인하지 못할 때 (CenterUser::hasAlive). 회원앱이 이 문구로 회원권 없음 모달을 고른다
    const NO_MEMBERSHIP_MESSAGE = '등록된 회원권이 없어요';

    // 오늘 이미 입장해서 체크인하지 못할 때 (CenterUser::checkIn)
    const ALREADY_CHECKED_IN_MESSAGE = '오늘은 이미 체크인했습니다.';

    const LOCATION_AGREEMENT_REQUIRED_MESSAGE = '위치기반서비스 이용약관에 동의해야 비콘으로 체크인할 수 있어요.';

    public static function countOn(int $centerId, string $date): int
    {
        return static::query()
            ->where('center_id', $centerId)
            ->where('checked_in_on', $date)
            ->count();
    }

    /*
     * 체크인 최근 출석 행의 그날 운동 (Figma 수정본 체크인 1:5858 최근 출석의 운동 부위 칩과 운동 시간 칩).
     * 같은 명부 행이 체크인한 날 시작해 끝낸 운동을 한 번에 실어 둔다 (setRelation dayWorkouts). 진행 중인 운동은 들어가지 않는다
     * 운동 기록 저장이나 루틴의 마지막 세트로 끝난 운동이 들어가고, 부위, 유형을 고르지 않고 끝난 운동은 운동 시간에만 더한다
     */
    public static function loadDayWorkouts(Collection $checkIns): void
    {
        if ($checkIns->isEmpty()) {
            return;
        }

        $days = $checkIns->map(fn (CheckIn $checkIn) => Carbon::parse($checkIn->checked_in_on)->toDateString());
        $workoutsByDay = Workout::query()
            ->whereIn('center_user_id', $checkIns->pluck('center_user_id')->unique())
            ->whereNotNull('ended_at')
            ->whereBetween('started_at', ["{$days->min()} 00:00:00", "{$days->max()} 23:59:59"])
            ->orderBy('started_at')
            ->get()
            ->groupBy(fn (Workout $workout) => $workout->center_user_id . '|' . Carbon::parse($workout->started_at)->toDateString());

        $checkIns->each(fn (CheckIn $checkIn) => $checkIn->setRelation(
            'dayWorkouts',
            $workoutsByDay->get($checkIn->center_user_id . '|' . Carbon::parse($checkIn->checked_in_on)->toDateString(), collect())
        ));
    }

    // 그날 끝낸 운동에서 고른 운동 부위, 유형 (겹치지 않게, WorkoutType 순서). loadDayWorkouts 로 실어 둔 운동으로 센다
    public function getWorkoutTypes(): array
    {
        $types = $this->dayWorkouts->flatMap(fn (Workout $workout) => $workout->types ?? [])->unique()->all();

        return array_values(array_intersect(WorkoutType::getValues(), $types));
    }

    // 그날 끝낸 운동의 운동 시간(초) 합. 끝낸 운동이 없으면 null (최근 출석 행은 머문 시간을 보인다)
    public function getWorkoutSeconds(): ?int
    {
        return $this->dayWorkouts->isEmpty() ? null : (int) $this->dayWorkouts->sum(fn (Workout $workout) => $workout->getElapsedSeconds());
    }

    // 입장 6시간 뒤 명령(check-ins:close-open)이 채운 퇴장인지. 운동을 끝내 남은 퇴장과 관리자가 넣거나 고친 퇴장은 아니다
    public function isAutoCheckedOut(): bool
    {
        return (int) $this->is_auto_checked_out === 1;
    }

    /*
     * 회원이 끝낸 운동의 종료 시각을 이 출석의 퇴장으로 남길 수 있는지 (CenterUser::checkOutAfterWorkout).
     * 운동이 입장 전이나 입장 MAX_STAY_HOURS 뒤에 끝났으면 남기지 않는다. 퇴장 전이면 남기고, 자동 퇴장이면 그 전에 시작한 운동일 때만 바꾼다
     * (자동 퇴장 뒤에 시작한 운동은 그날 다시 와서 한 운동이다). 실제 퇴장(앞서 끝낸 운동, 관리자가 넣은 퇴장)은 바꾸지 않는다
     */
    public function canCheckOutAfter(Workout $workout): bool
    {
        $checkedInAt = Carbon::parse($this->checked_in_at);
        $endedAt = Carbon::parse($workout->ended_at);

        if ($endedAt->lt($checkedInAt) || $endedAt->gt($checkedInAt->copy()->addHours(self::MAX_STAY_HOURS))) {
            return false;
        }

        if ($this->checked_out_at === null) {
            return true;
        }

        return $this->isAutoCheckedOut() && Carbon::parse($workout->started_at)->lte(Carbon::parse($this->checked_out_at));
    }

    /*
     * 실제로 퇴장한 지 RESUME_MINUTES 안이라 운동을 다시 시작하면 그 방문을 이어가는지 (CenterUser::resumeTodayCheckIn).
     * 자동 퇴장은 실제로 나간 시각이 아니라 이어가지 않는다. 입장 AUTO_CHECK_OUT_HOURS 가 지났으면 이어가지 않는다.
     * 이어가도 곧 자동 퇴장(입장 시각 + 6시간)이 다시 시작한 운동보다 앞선 시각으로 남아, 그 운동을 끝내도 퇴장이 바뀌지 않는다
     */
    public function canResume(): bool
    {
        if ($this->checked_out_at === null || $this->isAutoCheckedOut()) {
            return false;
        }

        $checkedOutAt = Carbon::parse($this->checked_out_at);
        $autoCheckOutAt = Carbon::parse($this->checked_in_at)->addHours(self::AUTO_CHECK_OUT_HOURS);

        return now()->between($checkedOutAt, $checkedOutAt->copy()->addMinutes(self::RESUME_MINUTES)) && now()->lt($autoCheckOutAt);
    }

    // 머문 시간(분). 퇴장 전이거나 자동 퇴장(실제로 나간 시각이 아님, 사용자 결정 12-10)이면 null
    public function getDurationMinutes(): ?int
    {
        if ($this->checked_out_at === null || $this->isAutoCheckedOut()) {
            return null;
        }

        return (int) Carbon::parse($this->checked_in_at)->diffInMinutes(Carbon::parse($this->checked_out_at));
    }

    public function center()
    {
        return $this->belongsTo(Center::class)->withTrashed();
    }

    public function centerUser()
    {
        return $this->belongsTo(CenterUser::class)->withTrashed();
    }

    public function xpHistories()
    {
        return $this->hasMany(XpHistory::class);
    }

    public function pointHistories()
    {
        return $this->hasMany(PointHistory::class);
    }
}
