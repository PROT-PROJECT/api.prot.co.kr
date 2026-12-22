<?php

namespace App\Models;

use App\Traits\AutoOrder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection;

/*
 * 운동 라이브러리. 관리자가 등록하는 전체 공용 목록 하나를 관리자가 정한 순서로 보여준다.
 * 센터마다 가진 운동은 센터 보유 기구(center_exercises)로 고른다. 트레이너앱 운동추가는 지금 센터의 보유 기구이고, 기구 라이브러리는 전체 운동에 보유 여부를 붙여 보유하지 않은 운동을 가져온다 (정해야할것 09-A)
 */
class Exercise extends BaseModel
{
    use AutoOrder, HasFactory, SoftDeletes;

    // 관리자가 지운 운동을 보냈을 때 (회원 일지 작성 저장, 지난 수업 일지 작성의 운동 추가, 보유 기구에 더하기)
    const MISSING_MESSAGE = '없는 운동입니다.';

    // 대표 웹 보유 기구 탭 (ownership). 보내지 않으면 전체다
    const OWNERSHIP_OWNED = 'owned';
    const OWNERSHIP_NOT_OWNED = 'not_owned';
    const OWNERSHIPS = [self::OWNERSHIP_OWNED, self::OWNERSHIP_NOT_OWNED];

    protected $guarded = ['id'];

    protected $casts = [
    ];

    /*
     * 운동추가, 기구 라이브러리, 대표 보유 기구 표와 관리자 목록의 거르기. 부위는 그 부위 운동만 고르고 (상체 칩이 가슴, 등, 어깨를 묶지 않는다),
     * 검색어는 운동 이름과 기구에서 찾는다. 비어 있는 값은 거르지 않는다
     */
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

    // 보낸 운동 id 가 모두 지우지 않은 운동인지. 같은 운동을 두 번 보낼 수 있어 겹치는 id 는 하나로 센다
    public static function existsAll(Collection $exerciseIds): bool
    {
        $uniqueExerciseIds = $exerciseIds->map(fn ($exerciseId) => (int) $exerciseId)->unique();

        return static::query()->whereKey($uniqueExerciseIds)->count() === $uniqueExerciseIds->count();
    }

    // 그 센터의 보유 기구인 운동만 (트레이너앱 운동추가, 대표 웹 보유 탭)
    public function scopeInCenter(Builder $query, Center $center): void
    {
        $query->whereHas('centers', fn (Builder $centerQuery) => $centerQuery->whereKey($center->id));
    }

    // 그 센터의 보유 기구가 아닌 운동만 (대표 웹 미보유 탭)
    public function scopeNotInCenter(Builder $query, Center $center): void
    {
        $query->whereDoesntHave('centers', fn (Builder $centerQuery) => $centerQuery->whereKey($center->id));
    }

    // 그 센터의 보유 기구인지 is_owned 로 붙인다 (대표 웹 보유 기구 표, 트레이너앱 기구 라이브러리). ExerciseResource 가 1, 0 으로 내린다
    public function scopeWithIsOwned(Builder $query, Center $center): void
    {
        $query->withExists(['centers as is_owned' => fn (Builder $centerQuery) => $centerQuery->whereKey($center->id)]);
    }

    public function routineExercises()
    {
        return $this->hasMany(RoutineExercise::class);
    }

    // 이 운동을 보유 기구로 둔 센터 (center_exercises)
    public function centers()
    {
        return $this->belongsToMany(Center::class, 'center_exercises', 'exercise_id', 'center_id')->withTimestamps();
    }
}
