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

/*
 * 수업일지 임시저장과 임시저장 내역 시트. 진행 중 수업과 끝난 수업 모두 저장하고, 지우지 않고 계속 쌓는다 (정해야할것 08-F).
 * 불러오기는 API 가 없다 (목록의 content 로 작성 칸을 채운다)
 */
class LessonJournalDraftController extends ApiController
{
    /** 이 수업 일지의 임시저장, 최근 것부터. 시작 전 수업(일지 없음)은 빈 목록이다
     */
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

    /** 임시저장. 작성 칸 값(오늘 총평, 운동 행마다 코멘트와 고친 무게, 횟수, 외부 링크)을 그대로 남기고 일지의 총평, 코멘트, 대표 기록, 링크는 바꾸지 않는다
     */
    public function store(LessonJournalDraftRequest $request, Lesson $lesson)
    {
        $this->checkTrainerLessonOrFail($lesson);
        $comments = LessonJournal::toComments($request->validated()['exercises'] ?? []);
        $records = LessonJournal::toRecords($request->validated()['exercises'] ?? []);

        $result = DB::transaction(function () use ($request, $lesson, $comments, $records) {
            // 관리자가 일지를 지운 수업의 임시저장이 동시에 두 번 와도 일지가 하나만 생기게 수업 행을 잡는다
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

            // 관리자가 일지를 지운 수업은 운동 없이 다시 만든다. 거부한 요청이 빈 일지를 남기지 않게 확인을 마친 뒤에 만든다
            $journal = $lesson->journal ?? $lesson->journal()->create();

            return $journal->drafts()->create([
                'content' => [
                    'review' => $request->review,
                    // 고친 대표 무게와 횟수가 있는 운동 행은 그 값도 남긴다 (불러오면 작성 칸의 무게 및 횟수 조절을 채운다)
                    'exercises' => $comments->map(fn (?string $comment, int $exerciseId) => ['id' => $exerciseId, 'comment' => $comment, ...($records[$exerciseId] ?? [])])->values()->all(),
                    // 외부 링크를 보낸 저장만 남긴다 (불러오면 링크 시트의 주소를 채운다)
                    ...($request->has('link_url') ? ['link_url' => $request->link_url] : []),
                ],
            ]);
        });

        if (is_string($result)) {
            return $this->failed($result);
        }

        return $this->success(LessonJournalDraftResource::make($result->load(self::getSummaryRelations())));
    }

    // 시트 한 줄의 운동 이름을 고르는 일지 운동 행 (운동 이름까지)
    private static function getSummaryRelations(): array
    {
        return [
            'lessonJournal.exercises' => fn ($exerciseQuery) => $exerciseQuery->ordered(),
            'lessonJournal.exercises.exercise',
        ];
    }
}
