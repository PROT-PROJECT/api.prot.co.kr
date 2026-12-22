<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\NotificationRequest;
use App\Http\Resources\LessonResource;
use App\Http\Resources\NotificationResource;
use App\Models\CenterUser;
use App\Models\Lesson;
use App\Models\Notification;

/*
 * 회원 알림 화면. 지금 센터로 거르지 않고 모든 센터의 알림과 수업을 보여 준다 (정해야할것 15-F7).
 * 30일 지난 알림은 정리 스케줄이 돌기 전에도 목록, 개수에 넣지 않는다
 */
class NotificationController extends ApiController
{
    /** 알림 목록 (분류 칩)
     */
    public function index(NotificationRequest $request)
    {
        return NotificationResource::collection(Notification::getPageOf(auth()->user(), $request->category, $request->per_page ?? 10));
    }

    /** 칩 개수, 오늘 개수, 읽지 않은 수 (홈 종 아이콘 점), 다가오는 일정
     */
    public function summary(NotificationRequest $request)
    {
        // 로그인한 회원과 이어진 명부 행(모든 센터)의 가장 가까운 예정 수업
        $upcomingLesson = Lesson::query()
            ->with(['trainer', 'center'])
            ->whereIn('center_user_id', CenterUser::query()->where('user_id', auth()->id())->select('id'))
            ->upcoming()
            ->first();

        return $this->success([
            ...Notification::getCounts(auth()->user(), $request->category),
            'upcoming_lesson' => $upcomingLesson === null ? null : LessonResource::make($upcomingLesson),
        ]);
    }

    /** 모두 읽음
     */
    public function readAll()
    {
        Notification::readAllOf(auth()->user());

        return $this->success();
    }

    /** 한 건 읽음. 알림 카드를 누르거나 푸시를 열면 부른다 (카드가 그 알림이 가리키는 화면으로 간다)
     */
    public function read(Notification $notification)
    {
        if (!$notification->isReceivedBy(auth()->user())) {
            return $this->failed(Notification::NOT_MY_NOTIFICATION_MESSAGE);
        }

        $notification->markAsRead();

        return $this->success();
    }
}
