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

class LessonJournalSetController extends ApiController
{
    public function store(LessonJournalSetRequest $request, Lesson $lesson)
    {
        $this->checkTrainerLessonOrFail($lesson);

        $rejectedMessage = DB::transaction(function () use ($request, $lesson) {
            $lesson = Lesson::query()->lockForUpdate()->findOrFail($lesson->id);

            if ($lesson->status !== LessonStatus::IN_PROGRESS) {
                return Lesson::NOT_IN_PROGRESS_MESSAGE;
            }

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

            $lesson->resume();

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

            $journalExercise->clearEditedRecord();

            return null;
        });

        if ($rejectedMessage !== null) {
            return $this->failed($rejectedMessage);
        }

        return $this->success(LessonResource::make($lesson->refresh()->loadTrainerDetail()));
    }
}
