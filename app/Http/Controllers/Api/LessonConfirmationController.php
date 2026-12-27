<?php

namespace App\Http\Controllers\Api;

use App\Enums\LessonConfirmStatus;
use App\Enums\NotificationType;
use App\Http\Requests\LessonConfirmationRequest;
use App\Http\Resources\LessonResource;
use App\Models\Lesson;
use App\Services\Notifier;
use Illuminate\Support\Facades\DB;

// 회원앱 수업 확인. 받았어요면 차감하고, 받지 않았어요면 센터가 확인할 때까지 보류한다
class LessonConfirmationController extends ApiController
{
    public function index()
    {
        $lessons = Lesson::query()
            ->with(['trainer', 'center'])
            ->where('member_confirm_status', LessonConfirmStatus::PENDING)
            ->whereHas('centerUser', fn ($query) => $query->where('user_id', auth()->id()))
            ->orderBy('member_confirm_requested_at')
            ->orderBy('id')
            ->get();

        return LessonResource::collection($lessons);
    }

    public function update(LessonConfirmationRequest $request, Lesson $lesson)
    {
        if (!$lesson->isTakenBy(auth()->user())) {
            return $this->failed('내 수업만 확인할 수 있습니다.');
        }

        $rejectedMessage = DB::transaction(function () use ($request, $lesson) {
            $lesson = Lesson::query()->lockForUpdate()->findOrFail($lesson->id);

            if ($lesson->member_confirm_status !== LessonConfirmStatus::PENDING) {
                return '이미 처리한 수업입니다.';
            }

            $isReceived = $request->boolean('is_received');
            $lesson->update([
                'member_confirm_status' => $isReceived ? LessonConfirmStatus::CONFIRMED : LessonConfirmStatus::DISPUTED,
                'member_confirm_resolved_at' => now()->format('Y-m-d H:i:s'),
            ]);

            if (!$isReceived) {
                $name = $lesson->centerUser->name;
                Notifier::send([$lesson->trainer], NotificationType::LESSON_CONFIRM_DISPUTED, $name, '수업을 받지 않았다고 답했어요', $lesson);
                Notifier::sendToOwner($lesson->center, NotificationType::OWNER_LESSON_DISPUTED, '수업 확인이 보류되었습니다.', "{$name} 회원 · {$lesson->trainer->name} 트레이너", $lesson);
            }

            return null;
        });

        if ($rejectedMessage !== null) {
            return $this->failed($rejectedMessage);
        }

        return $this->success(LessonResource::make($lesson->refresh()->load(['trainer', 'center'])));
    }
}
