<?php

namespace App\Models;

use App\Enums\LessonConfirmStatus;
use App\Traits\FiltersByDays;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Support\Collection;

/*
 * 수업일지 (08). 수업 시작이 만들고, 상태 컬럼 없이 written_at 으로 작성 전과 작성을 나눈다.
 * 작성완료 전에는 회원에게 보이지 않고, 고쳐도 written_at 은 처음 작성한 시각으로 남는다 (정해야할것 08-E).
 * 작성자 칸이 없다. 수업의 트레이너가 작성자다
 */
class LessonJournal extends BaseModel
{
    use FiltersByDays, HasFactory;

    // 일지를 처음 회원에게 보내면 확인 대기 중인 수업의 자동 완료 기한이 그때부터 시작한다
    protected static function booted(): void
    {
        static::saved(function (LessonJournal $journal) {
            if ($journal->written_at === null || (!$journal->wasRecentlyCreated && !$journal->wasChanged('written_at'))) {
                return;
            }

            $lesson = $journal->lesson()->first();
            if ($lesson->member_confirm_status === LessonConfirmStatus::PENDING && $lesson->member_confirm_due_at === null) {
                $lesson->update(['member_confirm_due_at' => $lesson->newConfirmDueAt()]);
            }
        });
    }

    // 오늘 총평 최대 길이 (LessonJournalForm REVIEW_MAX_LENGTH)
    const REVIEW_MAX_LENGTH = 300;

    // 외부 링크 주소 최대 길이 (lesson_journals.link_url)
    const LINK_URL_MAX_LENGTH = 2048;

    const NOT_LESSON_EXERCISE_MESSAGE = '이 수업의 운동이 아닙니다.';

    const NOT_SAVED_MESSAGE = '저장한 수업일지만 보낼 수 있습니다.';

    const ALREADY_SENT_MESSAGE = '이미 회원에게 보낸 수업일지입니다.';

    // 회원에게 보내기 전 일지(written_at 이 빔)나 일지가 없는 수업(시작하지 않음)을 회원앱 수업일지확인, 첨부 자료와 대표 웹 첨부 자료에서 열 때
    const NOT_WRITTEN_MESSAGE = '아직 수업일지가 작성되지 않았어요.';

    // 링크를 붙이지 않은 일지의 첨부 자료 미리보기를 부를 때
    const NO_LINK_MESSAGE = '수업일지에 첨부한 링크가 없어요.';

    protected $guarded = ['id'];

    protected $casts = [
    ];

    /*
     * 운동 행(순서대로), 운동, 기록한 세트(완료 순서대로). 트레이너 수업 상세, 회원 수업일지확인, 관리자 상세가 같이 쓴다.
     * $prefix 는 이 일지를 가리키는 관계 이름이다 (예: 'journal.')
     */
    public static function getExerciseRelations(string $prefix = ''): array
    {
        return [
            "{$prefix}exercises" => fn ($exerciseQuery) => $exerciseQuery->ordered(),
            "{$prefix}exercises.exercise",
            "{$prefix}exercises.sets" => fn ($setQuery) => $setQuery->orderBy('created_at')->orderBy('id'),
        ];
    }

    /*
     * 지금 세트: 수업 루틴의 운동 order, 세트 order 순으로 이 일지에 기록이 없는 첫 루틴 세트 id. 다 했거나 루틴이 없으면 null.
     * 09 회원 운동의 지금 세트와 같은 규칙이다. 실어 둔 루틴과 운동 행의 세트를 쓴다
     */
    public function getCurrentRoutineSetId(): ?int
    {
        return $this->routine?->getNextRoutineSetId($this->getRecordedRoutineSetIds());
    }

    // 기록한 세트의 무게 x 횟수 합 (11 회원 상세 PT 내역 "총 6,840 kg"). 실어 둔 sets 로 센다
    public function getTotalVolume(): float
    {
        return $this->sets->sum(fn (LessonJournalSet $set) => (float) $set->weight * $set->reps);
    }

    // 요청의 운동 행 코멘트 목록 [{id, comment}] 을 [운동 행 id => 코멘트] 로 (작성완료, 임시저장, 관리자 수정). 같은 행을 두 번 보내면 뒤의 값이다
    public static function toComments(array $exercises): Collection
    {
        return collect($exercises)->mapWithKeys(fn (array $exercise) => [(int) $exercise['id'] => $exercise['comment'] ?? null]);
    }

    // 운동 행마다 코멘트를 바꾼다 ([운동 행 id => 코멘트]). 보내지 않은 운동 행은 그대로 둔다
    public function updateComments(Collection $comments): void
    {
        $comments->each(fn (?string $comment, int $exerciseId) => $this->exercises()->whereKey($exerciseId)->update(['comment' => $comment]));
    }

    // 운동 행마다 트레이너가 고친 대표 무게와 횟수 [운동 행 id => ['weight' => 무게, 'reps' => 횟수]]. 고치지 않아 무게를 보내지 않은 운동 행은 빠진다
    public static function toRecords(array $exercises): Collection
    {
        return collect($exercises)
            ->filter(fn (array $exercise) => isset($exercise['weight'], $exercise['reps']))
            ->mapWithKeys(fn (array $exercise) => [(int) $exercise['id'] => ['weight' => (float) $exercise['weight'], 'reps' => (int) $exercise['reps']]]);
    }

    // 운동 행마다 대표 무게와 횟수를 바꾼다 (toRecords). 수업 중 기록한 세트는 그대로 둔다
    public function updateRecords(Collection $records): void
    {
        $records->each(fn (array $record, int $exerciseId) => $this->exercises()->whereKey($exerciseId)->update($record));
    }

    // 이 일지 마지막 순서에 운동 행을 만든다 (시작 뒤 루틴에 더한 운동의 세트 완료, 지난 수업 일지 작성의 운동 추가)
    public function createExerciseAtEnd(array $attributes): LessonJournalExercise
    {
        return $this->exercises()->create([...$attributes, 'order' => $this->exercises()->max('order') + 1]);
    }

    // 이 일지에 기록한 루틴 세트 id. 루틴을 고쳐 세트가 지워진 기록(routine_set_id 가 빈 것)은 뺀다
    private function getRecordedRoutineSetIds(): Collection
    {
        return $this->exercises->flatMap(fn (LessonJournalExercise $exercise) => $exercise->sets)->pluck('routine_set_id')->filter()->values();
    }

    public function lesson()
    {
        return $this->belongsTo(Lesson::class);
    }

    // 관리자가 루틴을 지워도 일지에서 이름과 부위가 보인다
    public function routine()
    {
        return $this->belongsTo(Routine::class)->withTrashed();
    }

    public function exercises()
    {
        return $this->hasMany(LessonJournalExercise::class);
    }

    // 기록한 세트 (운동 행을 거친다). 트레이너 수업 목록의 총 볼륨이 쓴다
    public function sets()
    {
        return $this->hasManyThrough(LessonJournalSet::class, LessonJournalExercise::class);
    }

    public function drafts()
    {
        return $this->hasMany(LessonJournalDraft::class);
    }
}
