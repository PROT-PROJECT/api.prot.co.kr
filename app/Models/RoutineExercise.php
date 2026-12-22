<?php

namespace App\Models;

use App\Traits\AutoOrder;
use Illuminate\Database\Eloquent\Factories\HasFactory;

/*
 * 루틴 구성 운동. 순서는 저장 요청의 배열 순서대로 1 부터 매긴다 (화면 위가 작은 번호).
 * 루틴을 고칠 때 빠진 행은 soft delete 하지 않고 지운다. 세트는 같이 지워지고 회원 기록(WorkoutSet)은 남는다
 */
class RoutineExercise extends BaseModel
{
    use AutoOrder, HasFactory;

    protected $guarded = ['id'];

    protected $casts = [
    ];

    public function routine()
    {
        return $this->belongsTo(Routine::class)->withTrashed();
    }

    // 지운 운동도 루틴에서 이름이 보인다
    public function exercise()
    {
        return $this->belongsTo(Exercise::class)->withTrashed();
    }

    public function routineSets()
    {
        return $this->hasMany(RoutineSet::class);
    }
}
