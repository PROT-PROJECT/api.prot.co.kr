<?php

namespace App\Http\Controllers\Api\Trainer;

use App\Enums\LessonStatus;
use App\Http\Controllers\Api\ApiController;
use App\Http\Resources\LessonResource;
use App\Models\Center;
use App\Models\Conversation;
use App\Models\Lesson;

class HomeController extends ApiController
{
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

    private function findNextLesson(Center $center): ?Lesson
    {
        $centerLessons = Lesson::query()->where('trainer_id', auth()->id())->where('center_id', $center->id);

        return $centerLessons->clone()->where('status', LessonStatus::IN_PROGRESS)->first()
            ?? $centerLessons->clone()->upcoming()->scheduledOn(today()->toDateString())->first();
    }
}
