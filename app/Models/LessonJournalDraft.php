<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;

/*
 * 수업일지 임시저장. content 는 저장할 때의 작성 칸 값 {review, exercises: [{id, comment, weight, reps}], link_url(보낸 저장만)} 이고 exercises.id 는 수업일지 운동 행 id 다.
 * weight, reps 는 수업일지 작성에서 대표 무게와 횟수를 고친 운동 행에만 있다
 * 주인 칸이 없다. 수업의 트레이너가 주인이고 다른 트레이너는 수업 확인으로 막는다
 */
class LessonJournalDraft extends BaseModel
{
    use HasFactory;

    protected $guarded = ['id'];

    protected $casts = [
        'content' => 'array',
    ];

    /*
     * 임시저장 내역 시트 한 줄의 [운동 이름, 요약]. 운동 순서로 처음 코멘트가 있는 운동 행의 이름과 그 코멘트이고,
     * 코멘트가 하나도 없으면 운동 이름 없이 총평이다. 총평도 없이 무게와 횟수만 고친 저장은 처음 고친 운동 행의 이름과 그 값('82.5kg, 6회', 무게 0 은 맨몸)이다
 * 총평, 코멘트, 무게와 횟수 없이 외부 링크만 붙인 저장은 운동 이름 없이 링크 주소다
     * (Figma 내역 예시 '80kg 8회', 가운뎃점은 쉼표). 실어 둔 일지의 운동 행(lessonJournal.exercises.exercise)을 쓴다
     */
    public function getSummary(): array
    {
        $draftExercises = collect($this->content['exercises'])->keyBy(fn (array $exercise) => (int) $exercise['id']);
        $orderedExercises = $this->lessonJournal->exercises->sortBy(fn (LessonJournalExercise $exercise) => [$exercise->order, $exercise->id]);

        $commentedExercise = $orderedExercises->first(fn (LessonJournalExercise $exercise) => filled($draftExercises->get($exercise->id)['comment'] ?? null));
        if ($commentedExercise !== null) {
            return [$commentedExercise->exercise->name, $draftExercises[$commentedExercise->id]['comment']];
        }

        $recordedExercise = $orderedExercises->first(fn (LessonJournalExercise $exercise) => isset($draftExercises->get($exercise->id)['weight']));
        if (blank($this->content['review']) && $recordedExercise !== null) {
            $record = $draftExercises[$recordedExercise->id];

            $weightText = (float) $record['weight'] === 0.0 ? '맨몸' : ((float) $record['weight']) . 'kg';

            return [$recordedExercise->exercise->name, "{$weightText}, {$record['reps']}회"];
        }

        // 총평이 없으면 붙인 외부 링크 주소다 (링크만 임시저장한 경우)
        return [null, $this->content['review'] ?? $this->content['link_url'] ?? null];
    }

    public function lessonJournal()
    {
        return $this->belongsTo(LessonJournal::class);
    }
}
