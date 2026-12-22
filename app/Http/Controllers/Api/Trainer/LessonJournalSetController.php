<?php

namespace App\Http\Controllers\Api\Trainer;

use App\Enums\LessonStatus;
use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Trainer\LessonJournalSetRequest;
use App\Http\Resources\LessonResource;
use App\Models\Lesson;
use App\Models\LessonJournalSet;
use App\Models\RoutineSet;
use Illuminate\Support\Facades\DB;

/*
 * 수업 진행 중의 세트 완료 (정해야할것 08-B). 세트마다 실제 무게와 횟수를 남긴다.
 * 수업은 트레이너가 수업 종료로 끝내므로 마지막 세트를 마쳐도, 트레이너가 루틴을 고쳐 남은 세트가 없어져도 수업을 끝내지 않는다 (지금 세트가 null 이 된다).
 * 일시정지한 수업이면 세트를 남기면서 수업 시간을 다시 센다
 */
class LessonJournalSetController extends ApiController
{
    public function store(LessonJournalSetRequest $request, Lesson $lesson)
    {
        $this->checkTrainerLessonOrFail($lesson);

        $rejectedMessage = DB::transaction(function () use ($request, $lesson) {
            // 같은 세트 완료가 동시에 들어오면 수업 행 잠금으로 줄을 세운다. unique (lesson_journal_exercise_id, routine_set_id) 가 마지막으로 막는다
            $lesson = Lesson::query()->lockForUpdate()->findOrFail($lesson->id);

            if ($lesson->status !== LessonStatus::IN_PROGRESS) {
                return Lesson::NOT_IN_PROGRESS_MESSAGE;
            }

            // 관리자가 진행 중 수업의 일지를 지웠으면 고른 루틴을 알 수 없어 어느 세트도 이 루틴의 세트가 아니다
            $journal = $lesson->journal;
            $routineSet = $journal?->routine_id === null ? null : RoutineSet::query()
                ->ofRoutine($journal->routine_id)
                ->with('routineExercise')
                ->find($request->routine_set_id);

            if (!$routineSet) {
                return '이 루틴의 세트가 아닙니다.';
            }

            $isCompleted = LessonJournalSet::query()
                ->where('routine_set_id', $routineSet->id)
                ->whereHas('lessonJournalExercise', fn ($exerciseQuery) => $exerciseQuery->where('lesson_journal_id', $journal->id))
                ->exists();

            if ($isCompleted) {
                return '이미 완료한 세트입니다.';
            }

            // 멈춘 동안 세트를 마치면 수업 시간을 다시 센다 (회원 운동 세트 완료와 같다)
            $lesson->resume();

            // 시작 뒤 루틴에 더한 운동이면 일지 운동 행이 없어 이 일지 마지막 순서로 만든다
            $journalExercise = $journal->exercises()->where('routine_exercise_id', $routineSet->routine_exercise_id)->first()
                ?? $journal->createExerciseAtEnd([
                    'routine_exercise_id' => $routineSet->routine_exercise_id,
                    'exercise_id' => $routineSet->routineExercise->exercise_id,
                ]);

            $journalExercise->sets()->create([
                'routine_set_id' => $routineSet->id,
                'weight' => $request->weight,
                'reps' => $request->reps,
            ]);

            // 수업일지에서 고친 대표 기록이 있는 운동 행(관리자가 끝난 수업을 진행 중으로 되돌린 경우)은 새로 기록한 세트로 다시 고르게 비운다
            $journalExercise->clearEditedRecord();

            return null;
        });

        if ($rejectedMessage !== null) {
            return $this->failed($rejectedMessage);
        }

        return $this->success(LessonResource::make($lesson->refresh()->loadTrainerDetail()));
    }
}
