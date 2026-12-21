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

class LessonJournalExerciseController extends ApiController
{
    const NOT_COMPLETED_MESSAGE = '끝난 수업에만 운동을 추가할 수 있습니다.';

    public function store(LessonJournalExerciseRequest $request, Lesson $lesson)
    {
        $this->checkTrainerLessonOrFail($lesson);
        $requestedExercises = collect($request->validated()['exercises']);

        if (!Exercise::existsAll($requestedExercises->pluck('exercise_id'))) {
            return $this->failed(Exercise::MISSING_MESSAGE);
        }

        $rejectedMessage = DB::transaction(function () use ($lesson, $requestedExercises) {
            $lesson = Lesson::query()->with('journal')->lockForUpdate()->findOrFail($lesson->id);

            if ($lesson->status !== LessonStatus::COMPLETED) {
                return self::NOT_COMPLETED_MESSAGE;
            }

            if ($lesson->journal?->written_at !== null) {
                return LessonJournal::ALREADY_SENT_MESSAGE;
            }

            $journal = $lesson->journal ?? $lesson->journal()->create();

            $requestedExercises->each(function (array $requestedExercise) use ($journal) {
                $journalExercise = $journal->exercises()->where('exercise_id', $requestedExercise['exercise_id'])->ordered()->first()
                    ?? $journal->createExerciseAtEnd(['exercise_id' => $requestedExercise['exercise_id']]);

                $journalExercise->sets()->createMany(collect($requestedExercise['sets'])->map(fn (array $set) => ['weight' => $set['weight'], 'reps' => $set['reps']])->all());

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
