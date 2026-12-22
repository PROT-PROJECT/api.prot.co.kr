<?php

namespace App\Http\Controllers\Api;

use App\Enums\LessonStatus;
use App\Http\Requests\LessonRequest;
use App\Http\Resources\LessonResource;
use App\Models\Lesson;
use App\Models\LessonJournal;
use Illuminate\Database\Eloquent\Builder;

/*
 * 회원 마이피티(다가오는 일정, 지난 수업)와 수업일지확인. 마이피티 목록은 지금 센터 명부 행의 수업만 보고 취소한 수업은 늘 뺀다.
 * 수업일지확인은 헬스장을 바꾼 뒤에도 내 계정의 수업(어느 센터 명부 행이든)이면 연다 (예전 센터 대화의 수업 안내 카드, Lesson::isTakenBy).
 * 수업일지는 트레이너가 작성완료한 뒤에만 보인다 (정해야할것 08-E)
 */
class LessonController extends ApiController
{
    /** 다가오는 일정(status SCHEDULED): 오늘 0시 이후의 예정, 진행 중 수업을 가까운 것부터. 마이피티는 per_page 1 로 첫 수업만 받는다.
     * 지난 수업(status COMPLETED)과 상태를 주지 않은 목록은 최근 수업부터다. 카드 장소(center), 트레이너, 제목(journal.body_part), 운동 칩을 같이 싣는다
     */
    public function index(LessonRequest $request)
    {
        $centerUser = $this->getCurrentCenterUserOrFail();
        $isUpcoming = $request->status === LessonStatus::SCHEDULED;

        $lessons = Lesson::query()
            ->with([
                'trainer',
                'center',
                'journal.exercises' => fn ($exerciseQuery) => $exerciseQuery->ordered(),
                'journal.exercises.exercise',
            ])
            ->where('center_user_id', $centerUser->id)
            ->notCanceled()
            ->when($request->filled('status'), fn (Builder $query) => $query->whereStatusChip($request->status))
            ->when($isUpcoming, fn (Builder $query) => $query->where('scheduled_started_at', '>=', today()->format('Y-m-d H:i:s')))
            ->orderBy('scheduled_started_at', $isUpcoming ? 'asc' : 'desc')
            ->orderBy('id', $isUpcoming ? 'asc' : 'desc')
            ->paginate($request->per_page ?? 10);

        return LessonResource::collection($lessons);
    }

    /** 수업일지확인: 트레이너 카드, 날짜와 수업 시간, 운동 카드(대표 세트, 코멘트), 오늘 총평, 작성자 줄
     */
    public function show(Lesson $lesson)
    {
        // 다른 회원의 수업은 볼 수 없다. 헬스장을 바꾼 뒤에도 내 명부 행(어느 센터든)의 수업은 내 수업이라 볼 수 있다.
        // 대화의 수업 안내 카드([수업일지 열기], [만족도 응답])는 예전 센터 대화에도 남고, 만족도 응답과 같은 기준이다 (Lesson::isTakenBy)
        if (!$lesson->isTakenBy(auth()->user())) {
            return $this->failed(Lesson::NOT_MY_LESSON_MESSAGE);
        }

        $lesson->load(['trainer', ...LessonJournal::getExerciseRelations('journal.')]);

        if ($lesson->journal?->written_at === null) {
            return $this->failed(LessonJournal::NOT_WRITTEN_MESSAGE);
        }

        return $this->success(LessonResource::make($lesson));
    }
}
