<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;

// 회원이 완료한 세트의 실제 무게와 횟수. 완료 시각은 created_at 이다
class WorkoutSet extends BaseModel
{
    use HasFactory;

    protected $guarded = ['id'];

    protected $casts = [
    ];

    public function workout()
    {
        return $this->belongsTo(Workout::class);
    }

    // 트레이너가 루틴을 고쳐 세트를 지우면 routine_set_id 가 비어 null 이다
    public function routineSet()
    {
        return $this->belongsTo(RoutineSet::class);
    }

    public function exercise()
    {
        return $this->belongsTo(Exercise::class)->withTrashed();
    }
}
