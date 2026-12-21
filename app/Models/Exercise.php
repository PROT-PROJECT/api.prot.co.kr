<?php

namespace App\Models;

use App\Traits\AutoOrder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection;

class Exercise extends BaseModel
{
    use AutoOrder, HasFactory, SoftDeletes;

    const MISSING_MESSAGE = '없는 운동입니다.';

    const OWNERSHIP_OWNED = 'owned';
    const OWNERSHIP_NOT_OWNED = 'not_owned';
    const OWNERSHIPS = [self::OWNERSHIP_OWNED, self::OWNERSHIP_NOT_OWNED];

    protected $guarded = ['id'];

    protected $casts = [
    ];

    public function scopeSearch(Builder $query, ?string $part, ?string $word): void
    {
        $query->when(filled($part), fn (Builder $partQuery) => $partQuery->where($partQuery->qualifyColumn('part'), $part))
            ->when(filled($word), function (Builder $wordQuery) use ($word) {
                $wordQuery->where(function (Builder $nameQuery) use ($word) {
                    $nameQuery->where($nameQuery->qualifyColumn('name'), 'like', '%' . $word . '%')
                        ->orWhere($nameQuery->qualifyColumn('equipment'), 'like', '%' . $word . '%');
                });
            });
    }

    public static function existsAll(Collection $exerciseIds): bool
    {
        $uniqueExerciseIds = $exerciseIds->map(fn ($exerciseId) => (int) $exerciseId)->unique();

        return static::query()->whereKey($uniqueExerciseIds)->count() === $uniqueExerciseIds->count();
    }

    public function scopeInCenter(Builder $query, Center $center): void
    {
        $query->whereHas('centers', fn (Builder $centerQuery) => $centerQuery->whereKey($center->id));
    }

    public function scopeNotInCenter(Builder $query, Center $center): void
    {
        $query->whereDoesntHave('centers', fn (Builder $centerQuery) => $centerQuery->whereKey($center->id));
    }

    public function scopeWithIsOwned(Builder $query, Center $center): void
    {
        $query->withExists(['centers as is_owned' => fn (Builder $centerQuery) => $centerQuery->whereKey($center->id)]);
    }

    public function routineExercises()
    {
        return $this->hasMany(RoutineExercise::class);
    }

    public function centers()
    {
        return $this->belongsToMany(Center::class, 'center_exercises', 'exercise_id', 'center_id')->withTimestamps();
    }
}
