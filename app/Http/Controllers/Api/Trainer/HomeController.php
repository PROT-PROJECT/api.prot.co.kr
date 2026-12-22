<?php

namespace App\Http\Controllers\Api\Trainer;

use App\Enums\LessonStatus;
use App\Http\Controllers\Api\ApiController;
use App\Http\Resources\LessonResource;
use App\Models\Center;
use App\Models\Conversation;
use App\Models\Lesson;

/*
 * 트레이너앱 홈 요약 카드와 다음 수업 카드 가운데 다른 묶음 API 에 없는 값 (03). 오늘 PT, 승인 대기, 이번달, 등록 회원 없음 판단은 08, 07, 10, 11 API 를 쓴다.
 * 받는 값이 없어 FormRequest 를 두지 않는다
 */
class HomeController extends ApiController
{
    /** 문의 카드 "1 응답": 12 트레이너 대화 목록과 같은 대화 가운데 읽지 않은 메시지가 있는 대화 수 (메시지 수가 아니다, 정해야할것 03-B).
     * 지금 센터가 없으면(비었거나 그 센터 소속이 없거나 퇴사) 실패가 아니라 0 이다 (10 이번달 현황과 같다)
     */
    public function index()
    {
        $center = auth()->user()->getCurrentCenter();

        if ($center === null) {
            return $this->success(['unread_conversation_count' => 0, 'next_lesson' => null]);
        }

        $nextLesson = $this->findNextLesson($center);

        return $this->success([
            'unread_conversation_count' => Conversation::query()
                ->whereListedForTrainer(auth()->user(), $center->id)
                ->whereHasUnreadFor(auth()->user())
                ->count(),
            'next_lesson' => $nextLesson === null ? null : LessonResource::make($nextLesson->load('centerUser')),
        ]);
    }

    /*
     * 다음 수업 카드와 오늘의 일정에서 강조하는 수업 (Figma 수정본 홈 1:10657, 1:11230). 지금 센터에서 진행 중인 수업이 먼저고,
     * 없으면 오늘 예정 수업 가운데 예약 시간이 끝나지 않은 가장 빠른 수업이다 (시작 시각이 지났어도 끝나기 전이면 넣는다). 없으면 null 이다.
     * 예약 시간이 끝나도록 시작하지 않은 수업(is_start_missed)은 지난 수업으로 기록하는 수업이라 넣지 않는다
     */
    private function findNextLesson(Center $center): ?Lesson
    {
        $centerLessons = Lesson::query()->where('trainer_id', auth()->id())->where('center_id', $center->id);

        return $centerLessons->clone()->where('status', LessonStatus::IN_PROGRESS)->first()
            ?? $centerLessons->clone()->upcoming()->scheduledOn(today()->toDateString())->first();
    }
}
