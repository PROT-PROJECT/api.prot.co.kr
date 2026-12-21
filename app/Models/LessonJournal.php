<?php

namespace App\Models;

use App\Traits\FiltersByDays;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Support\Collection;

class LessonJournal extends BaseModel
{
    use FiltersByDays, HasFactory;

    const REVIEW_MAX_LENGTH = 300;

    const LINK_URL_MAX_LENGTH = 2048;

    const NOT_LESSON_EXERCISE_MESSAGE = '이 수업의 운동이 아닙니다.';

    const NOT_SAVED_MESSAGE = '저장한 수업일지만 보낼 수 있습니다.';

    const ALREADY_SENT_MESSAGE = '이미 회원에게 보낸 수업일지입니다.';

    const NOT_WRITTEN_MESSAGE = '아직 수업일지가 작성되지 않았어요.';

    const NO_LINK_MESSAGE = '수업일지에 첨부한 링크가 없어요.';

    protected $guarded = ['id'];

    protected $casts = [
    ];

    public static function getExerciseRelations(string $prefix = ''): array
    {
        return [
            "{$prefix}exercises" => fn ($exerciseQuery) => $exerciseQuery->ordered(),
            "{$prefix}exercises.exercise",
            "{$prefix}exercises.sets" => fn ($setQuery) => $setQuery->orderBy('created_at')->orderBy('id'),
        ];
    }

    public function getCurrentRoutineSetId(): ?int
    {
        return $this->routine?->getNextRoutineSetId($this->getRecordedRoutineSetIds());
    }

    public function getTotalVolume(): float
    {
        return $this->sets->sum(fn (LessonJournalSet $set) => (float) $set->weight * $set->reps);
    }

    public static function toComments(array $exercises): Collection
    {
        return collect($exercises)->mapWithKeys(fn (array $exercise) => [(int) $exercise['id'] => $exercise['comment'] ?? null]);
    }

    public function updateComments(Collection $comments): void
    {
        $comments->each(fn (?string $comment, int $exerciseId) => $this->exercises()->whereKey($exerciseId)->update(['comment' => $comment]));
    }

    public static function toRecords(array $exercises): Collection
    {
        return collect($exercises)
            ->filter(fn (array $exercise) => isset($exercise['weight'], $exercise['reps']))
            ->mapWithKeys(fn (array $exercise) => [(int) $exercise['id'] => ['weight' => (float) $exercise['weight'], 'reps' => (int) $exercise['reps']]]);
    }

    public function updateRecords(Collection $records): void
    {
        $records->each(fn (array $record, int $exerciseId) => $this->exercises()->whereKey($exerciseId)->update($record));
    }

    public function createExerciseAtEnd(array $attributes): LessonJournalExercise
    {
        return $this->exercises()->create([...$attributes, 'order' => $this->exercises()->max('order') + 1]);
    }

    private function getRecordedRoutineSetIds(): Collection
    {
        return $this->exercises->flatMap(fn (LessonJournalExercise $exercise) => $exercise->sets)->pluck('routine_set_id')->filter()->values();
    }

    public function lesson()
    {
        return $this->belongsTo(Lesson::class);
    }

    public function routine()
    {
        return $this->belongsTo(Routine::class)->withTrashed();
    }

    public function exercises()
    {
        return $this->hasMany(LessonJournalExercise::class);
    }

    public function sets()
    {
        return $this->hasManyThrough(LessonJournalSet::class, LessonJournalExercise::class);
    }

    public function drafts()
    {
        return $this->hasMany(LessonJournalDraft::class);
    }
}
