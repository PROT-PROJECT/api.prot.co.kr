<?php

namespace App\Http\Controllers\Api\Trainer;

use App\Enums\LessonStatus;
use App\Enums\MessageType;
use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Trainer\LessonJournalRequest;
use App\Http\Resources\LessonResource;
use App\Models\Conversation;
use App\Models\Lesson;
use App\Models\LessonJournal;
use Illuminate\Support\Facades\DB;

class LessonJournalController extends ApiController
{
    public function update(LessonJournalRequest $request, Lesson $lesson)
    {
        $this->checkTrainerLessonOrFail($lesson);
        $comments = LessonJournal::toComments($request->validated()['exercises'] ?? []);
        $records = LessonJournal::toRecords($request->validated()['exercises'] ?? []);

        $rejectedMessage = DB::transaction(function () use ($request, $lesson, $comments, $records) {
            $lesson = Lesson::lockForLessonNotice($lesson);

            if ($lesson->status !== LessonStatus::COMPLETED) {
                return '수업을 종료한 뒤 일지를 작성할 수 있습니다.';
            }

            if (!$lesson->hasJournalExercises($comments->keys())) {
                return LessonJournal::NOT_LESSON_EXERCISE_MESSAGE;
            }

            $journal = $lesson->journal ?? $lesson->journal()->create();

            $isSending = $request->filled('send') ? $request->boolean('send') : true;
            $isFirstWritten = $isSending && $journal->written_at === null;

            $journal->update([
                'review' => $request->review,
                ...($request->has('link_url') ? ['link_url' => $request->link_url] : []),
                'saved_at' => $journal->saved_at ?? now()->format('Y-m-d H:i:s'),
                'written_at' => $isFirstWritten ? now()->format('Y-m-d H:i:s') : $journal->written_at,
            ]);
            $journal->updateComments($comments);
            $journal->updateRecords($records);

            if ($isFirstWritten) {
                Conversation::sendLessonNotice($lesson, MessageType::JOURNAL_ARRIVED);
            }

            return null;
        });

        if ($rejectedMessage !== null) {
            return $this->failed($rejectedMessage);
        }

        return $this->success(LessonResource::make($lesson->refresh()->loadTrainerDetail()));
    }

    public function send(LessonJournalRequest $request, Lesson $lesson)
    {
        $this->checkTrainerLessonOrFail($lesson);

        $rejectedMessage = DB::transaction(function () use ($lesson) {
            $lesson = Lesson::lockForLessonNotice($lesson)->load('journal');

            if ($lesson->journal === null || $lesson->journal->saved_at === null) {
                return LessonJournal::NOT_SAVED_MESSAGE;
            }

            if ($lesson->journal->written_at !== null) {
                return LessonJournal::ALREADY_SENT_MESSAGE;
            }

            $lesson->journal->update(['written_at' => now()->format('Y-m-d H:i:s')]);
            Conversation::sendLessonNotice($lesson, MessageType::JOURNAL_ARRIVED);

            return null;
        });

        if ($rejectedMessage !== null) {
            return $this->failed($rejectedMessage);
        }

        return $this->success(LessonResource::make($lesson->refresh()->loadTrainerDetail()));
    }
}
