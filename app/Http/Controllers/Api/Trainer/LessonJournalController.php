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

/*
 * 수업일지 작성완료, 수정완료. 종료한 수업에만 쓰고, 처음 작성완료할 때 회원과의 대화에 수업일지 도착 카드(JOURNAL_ARRIVED)가 들어가고 회원에게 수업일지 도착 알림이 간다.
 * 고쳐도 작성일(written_at)은 처음 작성한 시각으로 남는다 (정해야할것 08-E)
 * 지난 수업 기록(Figma 수정본 1005:7936 "이 일지는 저장한 뒤 회원에게 따로 보낼 수 있어요.")은 send 0 으로 저장만 하고(saved_at), 회원에게 보이고 알리는 것은 보내기(send)가 한다.
 * 작성완료는 저장과 보내기를 한 번에 해서 saved_at 과 written_at 이 같다
 * 운동 행마다 고친 대표 무게와 횟수(Figma 수정본 1:12240 무게 및 횟수 조절)는 운동 행에 남기고, 수업 중 기록한 세트는 그대로 둔다
 * 외부 링크(link_url, 추가 PT 일지 링크 시트)는 보낸 때만 바꾼다. 지난 수업 기록처럼 링크를 보내지 않는 화면의 저장은 붙인 링크를 그대로 둔다
 */
class LessonJournalController extends ApiController
{
    public function update(LessonJournalRequest $request, Lesson $lesson)
    {
        $this->checkTrainerLessonOrFail($lesson);
        $comments = LessonJournal::toComments($request->validated()['exercises'] ?? []);
        $records = LessonJournal::toRecords($request->validated()['exercises'] ?? []);

        $rejectedMessage = DB::transaction(function () use ($request, $lesson, $comments, $records) {
            // 작성완료가 두 번 들어와도 카드와 알림이 한 번만 가게 수업 행을 잡은 뒤 작성일을 본다
            $lesson = Lesson::lockForLessonNotice($lesson);

            if ($lesson->status !== LessonStatus::COMPLETED) {
                return '수업을 종료한 뒤 일지를 작성할 수 있습니다.';
            }

            if (!$lesson->hasJournalExercises($comments->keys())) {
                return LessonJournal::NOT_LESSON_EXERCISE_MESSAGE;
            }

            // 관리자가 일지를 지운 수업은 운동 없이 다시 만든다. 거부한 요청이 빈 일지를 남기지 않게 확인을 마친 뒤에 만든다
            $journal = $lesson->journal ?? $lesson->journal()->create();

            // send 를 비우면 보낸다 (작성완료). 저장만 하라고 해도 이미 보낸 일지는 보낸 채로 고친다 (보내기를 되돌리지 않는다)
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

            // 앱과 이어지지 않은 회원(명부 user 가 빈)은 카드를 만들지 않고, 탈퇴한 회원은 알림 잡이 뺀다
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

    /** 저장한 일지를 회원에게 보내기 (지난 수업 기록 기록 완료의 [확인 후 보내기]로 연 수업일지 확인).
     * 보내면 회원에게 일지가 보이고(written_at) 작성완료와 같은 수업일지 도착 카드와 알림이 간다. 한 번만 보낸다
     */
    public function send(LessonJournalRequest $request, Lesson $lesson)
    {
        $this->checkTrainerLessonOrFail($lesson);

        $rejectedMessage = DB::transaction(function () use ($lesson) {
            // 두 번 눌러도 카드와 알림이 한 번만 가게 수업 행을 잡은 뒤 보낸 시각을 본다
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
