<?php

namespace App\Models;

use App\Enums\WorkoutStatus;
use App\Enums\WorkoutType;
use App\Traits\FiltersByDays;
use App\Traits\TracksPausedTime;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class Workout extends BaseModel
{
    use FiltersByDays, HasFactory, TracksPausedTime;

    protected $guarded = ['id'];

    protected $casts = [
        'types' => 'array',
    ];

    public function scopeStartedOn(Builder $query, Carbon $date): void
    {
        $query->whereWithinDays('started_at', $date->toDateString(), $date->toDateString());
    }

    public function scopeInProgressOn(Builder $query, Carbon $date): void
    {
        $query->whereNull($query->qualifyColumn('ended_at'))->startedOn($date);
    }

    public function scopeLatestInProgressToday(Builder $query, CenterUser $centerUser): void
    {
        $query->where($query->qualifyColumn('center_user_id'), $centerUser->id)
            ->inProgressOn(today())
            ->latest('started_at')
            ->latest('id');
    }

    public static function findTodayInProgress(CenterUser $centerUser): ?self
    {
        return self::query()->latestInProgressToday($centerUser)->first();
    }

    public static function findTodayLastEnded(CenterUser $centerUser): ?self
    {
        return self::query()
            ->where('center_user_id', $centerUser->id)
            ->startedOn(today())
            ->whereNotNull('ended_at')
            ->latest('ended_at')
            ->latest('id')
            ->first();
    }

    public static function getTodayStatus(?self $todayInProgressWorkout, ?self $todayEndedWorkout): string
    {
        if ($todayInProgressWorkout !== null) {
            return WorkoutStatus::IN_PROGRESS;
        }

        return $todayEndedWorkout !== null ? WorkoutStatus::ENDED : WorkoutStatus::BEFORE;
    }

    public function loadProgress(): static
    {
        return $this->load([
            ...Routine::getDetailRelations('routine.'),
            'workoutSets' => fn ($workoutSetQuery) => $workoutSetQuery->orderBy('id'),
        ]);
    }

    private function remainingRoutineSetQuery(): Builder
    {
        return RoutineSet::query()
            ->ofRoutine($this->routine_id)
            ->whereDoesntHave('workoutSets', fn ($workoutSetQuery) => $workoutSetQuery->where('workout_id', $this->id));
    }

    public function endIfNoRemainingSet(): bool
    {
        if ($this->ended_at !== null || $this->routine_id === null) {
            return false;
        }

        if ($this->remainingRoutineSetQuery()->exists()) {
            return false;
        }

        $this->end();

        return true;
    }

    public function end(): void
    {
        $this->resume();
        $this->update(['ended_at' => now()->format('Y-m-d H:i:s')]);
    }

    public function record(array $types): bool
    {
        $hasEnded = $this->ended_at === null;

        if ($hasEnded) {
            $this->end();
        }

        $this->update(['types' => array_values(array_intersect(WorkoutType::getValues(), $types))]);

        return $hasEnded;
    }

    public function getElapsedSeconds(): int
    {
        return $this->countElapsedSeconds();
    }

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

    public function routine()
    {
        return $this->belongsTo(Routine::class)->withTrashed();
    }

    public function workoutSets()
    {
        return $this->hasMany(WorkoutSet::class);
    }
}
