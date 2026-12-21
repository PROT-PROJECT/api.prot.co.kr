<?php

namespace App\Models;

use App\Enums\Weekday;
use App\Traits\FiltersByDays;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection;

class Routine extends BaseModel
{
    use FiltersByDays, HasFactory, SoftDeletes;

    protected $guarded = ['id'];

    protected $casts = [
        'repeat_weekdays' => 'array',
    ];

    const MEMO_MAX_LENGTH = 500;

    public function scopeSaved(Builder $query): void
    {
        $query->where($query->qualifyColumn('is_draft'), 0);
    }

    public function scopeWithCardValues(Builder $query): void
    {
        $query->withCount('routineExercises')
            ->with(['routineExercises' => fn ($routineExerciseQuery) => $routineExerciseQuery->ordered(), 'routineExercises.exercise']);
    }

    public static function getDetailRelations(string $prefix = ''): array
    {
        return [
            "{$prefix}routineExercises" => fn ($routineExerciseQuery) => $routineExerciseQuery->ordered(),
            "{$prefix}routineExercises.exercise",
            "{$prefix}routineExercises.routineSets" => fn ($routineSetQuery) => $routineSetQuery->ordered(),
        ];
    }

    public function loadDetail(): static
    {
        return $this->load(self::getDetailRelations())->loadCount('routineExercises');
    }

    public function getNextRoutineSetId(Collection $completedRoutineSetIds): ?int
    {
        return $this->getOrderedRoutineSets()
            ->first(fn (RoutineSet $routineSet) => !$completedRoutineSetIds->contains($routineSet->id))
            ?->id;
    }

    public function getOrderedRoutineSets(): Collection
    {
        return $this->routineExercises
            ->sortBy(fn (RoutineExercise $routineExercise) => [$routineExercise->order, $routineExercise->id])
            ->flatMap(fn (RoutineExercise $routineExercise) => $routineExercise->routineSets->sortBy(fn (RoutineSet $routineSet) => [$routineSet->order, $routineSet->id]))
            ->values();
    }

    public function isRepeatedOn(Carbon $date): bool
    {
        return in_array(Weekday::of($date), $this->repeat_weekdays ?? [], true);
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

    public function routineExercises()
    {
        return $this->hasMany(RoutineExercise::class);
    }

    public function lessonJournals()
    {
        return $this->hasMany(LessonJournal::class);
    }

    public function workouts()
    {
        return $this->hasMany(Workout::class);
    }

    public function notifications()
    {
        return $this->morphMany(Notification::class, 'notifiable');
    }
}
