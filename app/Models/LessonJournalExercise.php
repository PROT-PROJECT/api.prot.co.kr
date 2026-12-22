<?php

namespace App\Models;

use App\Traits\AutoOrder;
use Illuminate\Database\Eloquent\Factories\HasFactory;

/*
 * 수업일지 운동 기록. 수업을 시작할 때 루틴 구성 운동을 순서대로 옮기고, 시작 뒤 루틴에 더한 운동은 세트를 완료할 때 그 일지 마지막 순서로 생긴다.
 * 트레이너가 루틴을 고쳐 구성 운동을 지워도 남는다 (routine_exercise_id 만 빈다)
 */
class LessonJournalExercise extends BaseModel
{
    use AutoOrder, HasFactory;

    // 트레이너 코멘트 최대 길이. 화면 입력칸에 최대 길이가 없어 오늘 총평과 같게 둔다
    const COMMENT_MAX_LENGTH = 300;

    protected $guarded = ['id'];

    protected $casts = [
    ];

    /*
     * 대표 세트 {weight, reps} (운동 카드 80kg 8rep, 수업일지 작성의 무게와 횟수). 트레이너가 수업일지 작성, 수정에서 고친 값(weight, reps)이 있으면 그 값이고,
     * 없으면 기록한 세트 가운데 무게가 가장 큰 것, 같으면 횟수가 많은 것이다. 둘 다 없으면 null. 실어 둔 sets 로 고른다
     */
    public function getBestSet(): ?array
    {
        if ($this->weight !== null && $this->reps !== null) {
            return ['weight' => (float) $this->weight, 'reps' => (int) $this->reps];
        }

        $bestSet = $this->sets->sortByDesc(fn (LessonJournalSet $set) => [(float) $set->weight, $set->reps])->first();

        return $bestSet ? ['weight' => (float) $bestSet->weight, 'reps' => $bestSet->reps] : null;
    }

    // 수업일지에서 고친 대표 기록이 있으면 비운다. 세트를 새로 기록하면 그 세트로 대표 세트를 다시 고르게 한다 (세트 완료, 운동 추가)
    public function clearEditedRecord(): void
    {
        if ($this->weight !== null) {
            $this->update(['weight' => null, 'reps' => null]);
        }
    }

    public function lessonJournal()
    {
        return $this->belongsTo(LessonJournal::class);
    }

    // 트레이너가 루틴을 고쳐 그 구성 운동을 지우면 비어 null 이다
    public function routineExercise()
    {
        return $this->belongsTo(RoutineExercise::class);
    }

    // 관리자가 지운 운동도 일지에서 이름이 보인다
    public function exercise()
    {
        return $this->belongsTo(Exercise::class)->withTrashed();
    }

    public function sets()
    {
        return $this->hasMany(LessonJournalSet::class);
    }
}
