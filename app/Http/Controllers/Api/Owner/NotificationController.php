<?php

namespace App\Http\Controllers\Api\Owner;

use App\Http\Controllers\Api\ApiController;
use App\Http\Resources\NotificationResource;
use App\Models\Notification;
use Illuminate\Http\Request;

/*
 * 대표 웹 알림 패널. 지금 센터로 거르지 않고 가진 모든 지점의 알림을 보여 준다. 30일 지난 알림은 넣지 않는다
 */
class NotificationController extends ApiController
{
    /** 알림 목록. unread=1 이면 읽지 않은 것만
     */
    public function index(Request $request)
    {
        $page = Notification::getPageOf(auth()->user(), null, min(max($request->integer('per_page', 20), 1), 100), $request->boolean('unread'), $request->boolean('unhandled'));
        $page->getCollection()->load('subject');

        return NotificationResource::collection($page);
    }

    /** 전체 수(total_count)와 읽지 않은 수(unread_count)
     */
    public function summary()
    {
        return $this->success([
            ...Notification::getCounts(auth()->user(), null),
            'unhandled_count' => Notification::query()->whereMorphedTo('account', auth()->user())->recent()->unhandled()->count(),
        ]);
    }

    public function readAll()
    {
        Notification::readAllOf(auth()->user());

        return $this->success();
    }

    public function read(Notification $notification)
    {
        if (!$notification->isReceivedBy(auth()->user())) {
            return $this->failed(Notification::NOT_MY_NOTIFICATION_MESSAGE);
        }

        $notification->markAsRead();

        return $this->success();
    }
}
