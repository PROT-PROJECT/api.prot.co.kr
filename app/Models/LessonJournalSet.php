<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;

// 트레이너가 수업 중에 완료한 세트의 실제 무게와 횟수. 완료 시각은 created_at 이다. 완료한 세트만 행이 생긴다
class LessonJournalSet extends BaseModel
{
    use HasFactory;

    protected $guarded = ['id'];

    protected $casts = [
    ];

    public function lessonJournalExercise()
    {
        return $this->belongsTo(LessonJournalExercise::class);
    }

    // 트레이너가 루틴을 고쳐 세트를 지우면 routine_set_id 가 비어 null 이다
    public function routineSet()
    {
        return $this->belongsTo(RoutineSet::class);
    }
}
