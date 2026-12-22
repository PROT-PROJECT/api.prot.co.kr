<?php

namespace App\Models;

use App\Enums\Weekday;
use App\Traits\FiltersByDays;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection;

/*
 * 트레이너가 회원마다 짠 루틴 (화면 이름 회원 일지). 트레이너만 만들고 고치고, 지우는 것은 관리자만 한다 (정해야할것 09-H).
 * 임시저장(is_draft 1)은 트레이너 회원 루틴 목록에만 보이고, 저장한 일지는 임시저장으로 되돌리지 않는다 (정해야할것 09-E)
 */
class Routine extends BaseModel
{
    use FiltersByDays, HasFactory, SoftDeletes;

    protected $guarded = ['id'];

    protected $casts = [
        // 반복 요일 (Weekday MON ~ SUN 목록). 시작 알림을 켜면 이 요일마다 회원에게 알림을 보낸다
        'repeat_weekdays' => 'array',
    ];

    // 루틴 메모 최대 길이 (회원 일지 작성 루틴 메모)
    const MEMO_MAX_LENGTH = 500;

    // 저장한 일지 (회원 루틴 목록, 수업 루틴 선택, 루틴 시작)
    public function scopeSaved(Builder $query): void
    {
        $query->where($query->qualifyColumn('is_draft'), 0);
    }

    // 목록 카드: 운동 수와 운동 칩 (exercise 까지)
    public function scopeWithCardValues(Builder $query): void
    {
        $query->withCount('routineExercises')
            ->with(['routineExercises' => fn ($routineExerciseQuery) => $routineExerciseQuery->ordered(), 'routineExercises.exercise']);
    }

    /*
     * 상세에 싣는 관계: 구성 운동, 운동, 세트까지 order 순서로. 트레이너, 관리자 루틴 상세와 회원 운동 진행(Workout 의 routine)이 같이 쓴다.
     * $prefix 는 이 루틴을 가리키는 관계 이름이다 (예: 'routine.')
     */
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

    /*
     * 운동 order, 세트 order 순으로 놓은 이 루틴의 세트 가운데 $completedRoutineSetIds 에 없는 첫 세트 id. 다 했으면 null.
     * 회원 운동(Workout)의 지금 세트와 08 수업일지의 지금 세트가 같은 규칙을 쓴다
     */
    public function getNextRoutineSetId(Collection $completedRoutineSetIds): ?int
    {
        return $this->getOrderedRoutineSets()
            ->first(fn (RoutineSet $routineSet) => !$completedRoutineSetIds->contains($routineSet->id))
            ?->id;
    }

    // 운동 order, 세트 order 순으로 놓은 세트. 실어 둔 관계를 쓰고 없으면 읽는다
    public function getOrderedRoutineSets(): Collection
    {
        return $this->routineExercises
            ->sortBy(fn (RoutineExercise $routineExercise) => [$routineExercise->order, $routineExercise->id])
            ->flatMap(fn (RoutineExercise $routineExercise) => $routineExercise->routineSets->sortBy(fn (RoutineSet $routineSet) => [$routineSet->order, $routineSet->id]))
            ->values();
    }

    // 반복 요일에 그 날짜의 요일이 있는지 (루틴 시작 알림을 보낼 날인지)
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

    // 이 루틴으로 시작한 수업의 수업일지 (08)
    public function lessonJournals()
    {
        return $this->hasMany(LessonJournal::class);
    }

    public function workouts()
    {
        return $this->hasMany(Workout::class);
    }

    // 이 루틴을 가리키는 알림 (루틴 시작 알림을 하루 한 번만 만드는 확인)
    public function notifications()
    {
        return $this->morphMany(Notification::class, 'notifiable');
    }
}
