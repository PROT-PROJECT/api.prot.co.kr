<?php

namespace App\Http\Controllers\Api\Trainer;

use App\Enums\LessonStatus;
use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Trainer\LessonJournalExerciseRequest;
use App\Http\Resources\LessonResource;
use App\Models\Exercise;
use App\Models\Lesson;
use App\Models\LessonJournal;
use Illuminate\Support\Facades\DB;

/*
 * 지난 수업 일지 작성의 운동 추가 (Figma 에 없어 회원 일지 작성의 운동추가, 세트 설정 화면을 그대로 쓴다. 사용자 지시 12-08, 정해야할것 트레이너-18).
 * 앱에서 시작하지 않은 수업은 일지에 운동이 없어서, 트레이너가 진행한 운동과 세트별 무게, 횟수를 나중에 넣는다.
 * 끝난 수업의 회원에게 보내기 전 일지에만 더한다 (보낸 일지는 회원이 이미 본 기록이라 바꾸지 않는다). 진행 중 수업은 세트 완료(LessonJournalSetController)로 남긴다
 * 일지에 이미 있는 운동이면 그 운동 행에 세트를 더하고, 없으면 루틴 구성 운동 없이 일지 마지막 순서로 행을 만든다. 세트는 루틴 세트 없이 보낸 순서대로 남는다
 */
class LessonJournalExerciseController extends ApiController
{
    const NOT_COMPLETED_MESSAGE = '끝난 수업에만 운동을 추가할 수 있습니다.';

    public function store(LessonJournalExerciseRequest $request, Lesson $lesson)
    {
        $this->checkTrainerLessonOrFail($lesson);
        $requestedExercises = collect($request->validated()['exercises']);

        // 관리자가 지운 운동은 운동추가 목록에 없다. 하나라도 없으면 아무것도 더하지 않는다
        if (!Exercise::existsAll($requestedExercises->pluck('exercise_id'))) {
            return $this->failed(Exercise::MISSING_MESSAGE);
        }

        $rejectedMessage = DB::transaction(function () use ($lesson, $requestedExercises) {
            // 진행 확인, 보내기와 같이 들어와도 순서와 상태가 엇갈리지 않게 수업 행을 잡는다
            $lesson = Lesson::query()->with('journal')->lockForUpdate()->findOrFail($lesson->id);

            if ($lesson->status !== LessonStatus::COMPLETED) {
                return self::NOT_COMPLETED_MESSAGE;
            }

            if ($lesson->journal?->written_at !== null) {
                return LessonJournal::ALREADY_SENT_MESSAGE;
            }

            // 일지가 없는 끝난 수업(관리자가 완료로 바꾸거나 일지를 지운 수업)은 빈 일지를 만든다 (작성완료와 같다)
            $journal = $lesson->journal ?? $lesson->journal()->create();

            $requestedExercises->each(function (array $requestedExercise) use ($journal) {
                $journalExercise = $journal->exercises()->where('exercise_id', $requestedExercise['exercise_id'])->ordered()->first()
                    ?? $journal->createExerciseAtEnd(['exercise_id' => $requestedExercise['exercise_id']]);

                $journalExercise->sets()->createMany(collect($requestedExercise['sets'])->map(fn (array $set) => ['weight' => $set['weight'], 'reps' => $set['reps']])->all());

                // 수업일지에서 고친 대표 기록이 있으면 더한 세트로 다시 고르게 비운다 (세트 완료와 같다)
                $journalExercise->clearEditedRecord();
            });

            return null;
        });

        if ($rejectedMessage !== null) {
            return $this->failed($rejectedMessage);
        }

        return $this->success(LessonResource::make($lesson->refresh()->loadTrainerDetail()));
    }
}
