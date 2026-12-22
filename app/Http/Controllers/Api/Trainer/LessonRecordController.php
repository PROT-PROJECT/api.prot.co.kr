<?php

namespace App\Http\Controllers\Api\Trainer;

use App\Enums\LessonStatus;
use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Trainer\LessonRecordRequest;
use App\Http\Resources\LessonRecordResource;
use App\Http\Resources\LessonResource;
use App\Models\Lesson;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/*
 * 트레이너앱 지난 수업 기록 (Figma 수정본 1005:7633, 1005:21055, 08).
 * 예약 시간이 끝나도록 앱에서 시작하지 않은 수업과 일지를 저장하지 않은 끝난 수업을 고르고, 시작하지 않은 수업은 실제로 진행했는지 확인한 뒤 일지를 쓴다.
 * 일지 저장과 회원에게 보내기는 LessonJournalController 가 맡는다 (저장만 하면 회원에게 보이지 않는다). 내 수업 가운데 지금 센터 수업만 다룬다
 */
class LessonRecordController extends ApiController
{
    /** 지난 수업 기록 목록. 예약 시각이 최근인 수업부터 (화면은 날짜별로 묶는다)
     */
    public function index(LessonRecordRequest $request)
    {
        $center = $this->getCurrentCenterOrFail();

        $lessons = Lesson::query()
            ->with(['centerUser', 'journal' => fn ($journalQuery) => $journalQuery->withCount('drafts')])
            ->where('trainer_id', auth()->id())
            ->where('center_id', $center->id)
            ->needingRecord()
            ->orderByDesc('scheduled_started_at')
            ->orderByDesc('id')
            ->paginate($request->per_page ?? 20);

        return LessonRecordResource::collection($lessons);
    }

    /** 진행 확인 (수업을 진행했나요? [진행 확인 후 작성]). 실제 수업 시간을 남기고 수업을 끝낸 것으로 바꾸고, 일지를 쓸 수 있게 빈 일지를 만든다.
     * 실제 시각은 그 수업 예약 날짜의 시각이고 지금보다 뒤일 수 없다. 회원에게 수업 종료 카드와 알림은 보내지 않는다 (지난 수업이라 일지를 보낼 때 알린다).
     * 진행 확인으로 끝낸 수업은 일지를 회원에게 보내기 전까지 실제 시간을 다시 고칠 수 있다 (수업 일지 작성의 [수정]). 처음 확인한 시각(confirmed_at)은 바뀌지 않는다
     */
    public function confirm(LessonRecordRequest $request, Lesson $lesson)
    {
        $this->checkTrainerLessonOrFail($lesson);

        $result = DB::transaction(function () use ($request, $lesson) {
            // 두 번 눌러도 일지가 하나만 생기게 수업 행을 잡는다 (lesson_journals.lesson_id unique 가 마지막으로 막는다)
            $lesson = Lesson::query()->with('journal')->lockForUpdate()->findOrFail($lesson->id);

            if (!$lesson->canConfirmRecord()) {
                return Lesson::NOT_CONFIRMABLE_MESSAGE;
            }

            $lessonDate = Carbon::parse($lesson->scheduled_started_at)->format('Y-m-d');
            $endedAt = Carbon::parse("{$lessonDate} {$request->ended_at}");

            if ($endedAt->gt(now())) {
                return '아직 지나지 않은 시간은 넣을 수 없습니다.';
            }

            // 트레이너가 넣은 시각이 실제 수업 시간이라 멈춘 시간은 비운다 (관리자가 진행 중 수업을 예정으로 되돌린 수업에 지난 시작의 멈춘 시간이 남아 있을 수 있다)
            $lesson->update([
                'status' => LessonStatus::COMPLETED,
                'started_at' => "{$lessonDate} {$request->started_at}:00",
                'ended_at' => $endedAt->format('Y-m-d H:i:s'),
                'confirmed_at' => $lesson->confirmed_at ?? now()->format('Y-m-d H:i:s'),
                ...$lesson->getClearedPauseAttributes(),
            ]);

            if ($lesson->journal === null) {
                $lesson->journal()->create();
            }

            return $lesson;
        });

        if (is_string($result)) {
            return $this->failed($result);
        }

        return $this->success(LessonResource::make($result->refresh()->loadTrainerDetail()));
    }
}
