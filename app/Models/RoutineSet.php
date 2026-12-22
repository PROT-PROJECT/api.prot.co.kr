<?php

namespace App\Models;

use App\Traits\AutoOrder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;

// 루틴 세트 (목표 분류, 무게, 횟수). 순서는 저장 요청의 배열 순서대로 1 부터 매긴다 (SET 번호)
class RoutineSet extends BaseModel
{
    use AutoOrder, HasFactory;

    // 무게(kg)와 횟수 최댓값. decimal(5,1) 이 담는 값이고 회원, 트레이너 세트 기록도 같은 범위다 (정해야할것 09-D)
    const MAX_WEIGHT = 999.9;
    const MAX_REPS = 999;

    protected $guarded = ['id'];

    protected $casts = [
    ];

    // 이 루틴의 세트 (루틴 시작, 세트 완료, 운동 끝내기가 같이 쓴다)
    public function scopeOfRoutine(Builder $query, int $routineId): void
    {
        $query->whereHas('routineExercise', fn (Builder $routineExerciseQuery) => $routineExerciseQuery->where('routine_id', $routineId));
    }

    public function routineExercise()
    {
        return $this->belongsTo(RoutineExercise::class);
    }

    public function workoutSets()
    {
        return $this->hasMany(WorkoutSet::class);
    }
}
