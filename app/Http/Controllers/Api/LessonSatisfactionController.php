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

/*
 * 회원앱 수업 만족도 (Figma 수업 만족도 · 응답 1:8275). 대화의 수업 종료, 수업일지 도착 카드의 [만족도 응답]으로 들어온다.
 * 끝난 내 수업에 좋아요, 아쉬워요 중 하나로 응답하고 다시 들어와 바꿀 수 있다. 트레이너 프로필에는 좋아요를 고른 회원 수만 보인다.
 * 헬스장을 바꾼 뒤에도 예전 센터 수업에 응답할 수 있다 (예전 대화의 카드가 남는다)
 */
class LessonSatisfactionController extends ApiController
{
    /** 화면 위 카드 ("PT 11회차 · 수업 완료", "김민수 트레이너")와 지금 응답
     */
    public function show(Lesson $lesson)
    {
        $rejectedMessage = self::getRejectedMessage($lesson);

        if ($rejectedMessage !== null) {
            return $this->failed($rejectedMessage);
        }

        return $this->respondWithLesson($lesson);
    }

    /** 응답 저장. 좋아요로 바뀌면 수업 트레이너에게 수업 만족도 응답 알림이 간다 (트레이너앱 push 1:10839). 아쉬워요는 트레이너에게 알리지 않는다
     */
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

    /*
     * 수업(lesson)과 지금 센터에서 그 수업 트레이너의 프로필을 볼 수 있는지(is_trainer_viewable 0, 1).
     * 응답 완료 모달(1:6582)의 [트레이너 프로필 보기]는 볼 수 있을 때만 둔다. 퇴사한 트레이너, 헬스장을 바꾼 뒤의 예전 센터 트레이너는 프로필이 막혀서다
     */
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

    // 응답할 수 없는 수업이면 그 문구. 다른 회원의 수업, 끝나지 않은 수업(예정, 진행 중, 취소)은 응답할 수 없다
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
