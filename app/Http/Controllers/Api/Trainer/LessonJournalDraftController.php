<?php

namespace App\Http\Controllers\Api\Trainer;

use App\Enums\LessonStatus;
use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Trainer\LessonJournalDraftRequest;
use App\Http\Resources\LessonJournalDraftResource;
use App\Models\Lesson;
use App\Models\LessonJournal;
use App\Models\LessonJournalDraft;
use Illuminate\Support\Facades\DB;

class LessonJournalDraftController extends ApiController
{
    public function index(LessonJournalDraftRequest $request, Lesson $lesson)
    {
        $this->checkTrainerLessonOrFail($lesson);

        $drafts = LessonJournalDraft::query()
            ->with(self::getSummaryRelations())
            ->whereHas('lessonJournal', fn ($journalQuery) => $journalQuery->where('lesson_id', $lesson->id))
            ->latest()
            ->latest('id')
            ->paginate($request->per_page ?? 10);

        return LessonJournalDraftResource::collection($drafts);
    }

    public function store(LessonJournalDraftRequest $request, Lesson $lesson)
    {
        $this->checkTrainerLessonOrFail($lesson);
        $comments = LessonJournal::toComments($request->validated()['exercises'] ?? []);
        $records = LessonJournal::toRecords($request->validated()['exercises'] ?? []);

        $result = DB::transaction(function () use ($request, $lesson, $comments, $records) {
            $lesson = Lesson::query()->lockForUpdate()->findOrFail($lesson->id);

            if (!in_array($lesson->status, [LessonStatus::IN_PROGRESS, LessonStatus::COMPLETED], true)) {
                return '수업을 시작한 뒤 저장할 수 있습니다.';
            }

            if (!$lesson->hasJournalExercises($comments->keys())) {
                return LessonJournal::NOT_LESSON_EXERCISE_MESSAGE;
            }

            if (blank($request->review) && blank($request->link_url) && $comments->filter(fn (?string $comment) => filled($comment))->isEmpty() && $records->isEmpty()) {
                return '저장할 내용이 없습니다.';
            }

            $journal = $lesson->journal ?? $lesson->journal()->create();

            return $journal->drafts()->create([
                'content' => [
                    'review' => $request->review,
                    'exercises' => $comments->map(fn (?string $comment, int $exerciseId) => ['id' => $exerciseId, 'comment' => $comment, ...($records[$exerciseId] ?? [])])->values()->all(),
                    ...($request->has('link_url') ? ['link_url' => $request->link_url] : []),
                ],
            ]);
        });

        if (is_string($result)) {
            return $this->failed($result);
        }

        return $this->success(LessonJournalDraftResource::make($result->load(self::getSummaryRelations())));
    }

    private static function getSummaryRelations(): array
    {
        return [
            'lessonJournal.exercises' => fn ($exerciseQuery) => $exerciseQuery->ordered(),
            'lessonJournal.exercises.exercise',
        ];
    }
}
