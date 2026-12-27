<?php

namespace App\Http\Controllers\Api;

use App\Enums\LessonSatisfaction;
use App\Enums\LessonStatus;
use App\Enums\NotificationType;
use App\Http\Requests\LessonSatisfactionRequest;
use App\Http\Resources\LessonResource;
use App\Http\Resources\ReviewResource;
use App\Models\CenterUser;
use App\Models\Lesson;
use App\Models\Review;
use App\Models\Trainer;
use App\Services\Notifier;
use Illuminate\Support\Facades\DB;

class LessonSatisfactionController extends ApiController
{
    public function show(Lesson $lesson)
    {
        $rejectedMessage = self::getRejectedMessage($lesson);

        if ($rejectedMessage !== null) {
            return $this->failed($rejectedMessage);
        }

        return $this->respondWithLesson($lesson);
    }

    public function update(LessonSatisfactionRequest $request, Lesson $lesson)
    {
        $rejectedMessage = self::getRejectedMessage($lesson);

        if ($rejectedMessage !== null) {
            return $this->failed($rejectedMessage);
        }

        $result = DB::transaction(function () use ($request, $lesson) {
            Trainer::withTrashed()->whereKey($lesson->trainer_id)->sharedLock()->first();
            $centerUser = CenterUser::withTrashed()->lockForUpdate()->findOrFail($lesson->center_user_id);
            $lesson = Lesson::query()->lockForUpdate()->findOrFail($lesson->id);

            $rejectedMessage = self::getRejectedMessage($lesson);

            if ($rejectedMessage !== null) {
                return $rejectedMessage;
            }

            $satisfaction = $request->satisfaction;
            $isLikedNow = $satisfaction === LessonSatisfaction::LIKE && $lesson->satisfaction !== LessonSatisfaction::LIKE;

            if ($lesson->satisfaction !== $satisfaction) {
                $lesson->update([
                    'satisfaction' => $satisfaction,
                    'satisfaction_responded_at' => now()->format('Y-m-d H:i:s'),
                ]);
            }

            // 의견은 '아쉬워요' 에만 남는다. 예전 화면은 opinion 을 보내지 않으므로 그때는 그대로 둔다
            // 대표 전용 의견은 만족도와 무관하게 받는다. 보내지 않는 예전 화면이 좋아요로 바꾸면 지운다
            if ($request->has('opinion')) {
                $lesson->update(['satisfaction_opinion' => $request->opinion]);
            } elseif ($satisfaction === LessonSatisfaction::LIKE) {
                $lesson->update(['satisfaction_opinion' => null]);
            }

            if ($satisfaction === LessonSatisfaction::DISLIKE) {
                $lesson->keywords()->delete();
            } elseif ($request->has('keywords')) {
                $lesson->syncKeywords($request->keywords ?? []);
            }

            $createdReview = $request->has('review') ? self::saveReview($lesson, $request->review) : null;

            if ($createdReview !== null) {
                Notifier::send([$lesson->trainer], NotificationType::REVIEW_CREATED, $centerUser->name, '후기를 남겼어요', $createdReview);
            } elseif ($isLikedNow) {
                Notifier::send([$lesson->trainer], NotificationType::SATISFACTION_RECEIVED, '수업 만족도', '회원의 수업 만족도 응답이 도착했어요.', $lesson);
            }

            return $lesson;
        });

        if (is_string($result)) {
            return $this->failed($result);
        }

        return $this->respondWithLesson($result);
    }

    private static function saveReview(Lesson $lesson, ?string $content): ?Review
    {
        $review = $lesson->review;

        if ($content === null) {
            $review?->delete();

            return null;
        }

        if ($review !== null) {
            $review->update(['content' => $content]);

            return null;
        }

        return Review::query()->create([
            'center_id' => $lesson->center_id,
            'center_user_id' => $lesson->center_user_id,
            'trainer_id' => $lesson->trainer_id,
            'lesson_id' => $lesson->id,
            'content' => $content,
        ]);
    }

    private function respondWithLesson(Lesson $lesson)
    {
        $lesson->load(['trainer', 'review']);

        return $this->success([
            'lesson' => LessonResource::make($lesson),
            'keywords' => $lesson->getKeywordValues(),
            'review' => $lesson->review === null ? null : ReviewResource::make($lesson->review),
            'opinion' => $lesson->satisfaction_opinion,
            'is_trainer_viewable' => (int) $this->canViewTrainer($lesson->trainer),
        ]);
    }

    private static function getRejectedMessage(Lesson $lesson): ?string
    {
        if (!$lesson->isTakenBy(auth()->user())) {
            return Lesson::NOT_MY_LESSON_MESSAGE;
        }

        if ($lesson->status !== LessonStatus::COMPLETED) {
            return Lesson::NOT_COMPLETED_SATISFACTION_MESSAGE;
        }

        return null;
    }
}
