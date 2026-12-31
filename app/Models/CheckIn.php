<?php

namespace App\Models;

use App\Enums\WorkoutType;
use App\Services\AttendanceReward;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class CheckIn extends BaseModel
{
    use HasFactory;

    protected $guarded = ['id'];

    protected $casts = [
    ];

    public ?AttendanceReward $reward = null;

    const AUTO_CHECK_OUT_HOURS = 6;

    const RESUME_MINUTES = 30;

    const MAX_STAY_HOURS = 12;

    const NO_MEMBERSHIP_MESSAGE = '등록된 회원권이 없어요';

    const ALREADY_CHECKED_IN_MESSAGE = '오늘은 이미 체크인했습니다.';

    const LOCATION_AGREEMENT_REQUIRED_MESSAGE = '위치기반서비스 이용약관에 동의해야 비콘으로 체크인할 수 있어요.';

    public static function countOn(int $centerId, string $date): int
    {
        return static::query()
            ->where('center_id', $centerId)
            ->where('checked_in_on', $date)
            ->count();
    }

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

    public function getWorkoutTypes(): array
    {
        $types = $this->dayWorkouts->flatMap(fn (Workout $workout) => $workout->types ?? [])->unique()->all();

        return array_values(array_intersect(WorkoutType::getValues(), $types));
    }

    public function getWorkoutSeconds(): ?int
    {
        return $this->dayWorkouts->isEmpty() ? null : (int) $this->dayWorkouts->sum(fn (Workout $workout) => $workout->getElapsedSeconds());
    }

    public function isAutoCheckedOut(): bool
    {
        return (int) $this->is_auto_checked_out === 1;
    }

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

    public function canResume(): bool
    {
        if ($this->checked_out_at === null || $this->isAutoCheckedOut()) {
            return false;
        }

        $checkedOutAt = Carbon::parse($this->checked_out_at);
        $autoCheckOutAt = Carbon::parse($this->checked_in_at)->addHours(self::AUTO_CHECK_OUT_HOURS);

        return now()->between($checkedOutAt, $checkedOutAt->copy()->addMinutes(self::RESUME_MINUTES)) && now()->lt($autoCheckOutAt);
    }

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
