<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\NotificationRequest;
use App\Http\Resources\LessonResource;
use App\Http\Resources\NotificationResource;
use App\Models\CenterUser;
use App\Models\Lesson;
use App\Models\Notification;

class NotificationController extends ApiController
{
    public function index(NotificationRequest $request)
    {
        return NotificationResource::collection(Notification::getPageOf(auth()->user(), $request->category, $request->per_page ?? 10));
    }

    public function summary(NotificationRequest $request)
    {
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
