<?php

namespace App\Http\Controllers\Api\Owner;

use App\Enums\LessonConfirmStatus;
use App\Enums\LessonStatus;
use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Owner\LessonConfirmationRequest;
use App\Http\Resources\LessonResource;
use App\Models\Lesson;
use App\Models\PtTicket;
use Illuminate\Support\Facades\DB;

// 회원이 받지 않았다고 답한 수업을 센터가 처리한다
class LessonConfirmationController extends ApiController
{
    public function index()
    {
        $center = $this->getCurrentCenterOrFail();

        $lessons = Lesson::query()
            ->with(['centerUser', 'trainer'])
            ->where('center_id', $center->id)
            ->where('member_confirm_status', LessonConfirmStatus::DISPUTED)
            ->orderBy('scheduled_started_at')
            ->orderBy('id')
            ->get();

        return LessonResource::collection($lessons);
    }

    /** is_deducted 1 이면 수업한 것으로 차감하고, 0 이면 수업을 취소해 회차를 돌려준다
     */
    public function update(LessonConfirmationRequest $request, Lesson $lesson)
    {
        $center = $this->getCurrentCenterOrFail();

        if ($lesson->center_id !== $center->id) {
            return $this->failed('자기 헬스장 수업만 처리할 수 있습니다.');
        }

        $rejectedMessage = DB::transaction(function () use ($request, $lesson) {
            $lesson = Lesson::lockForLessonNotice($lesson);

            if ($lesson->member_confirm_status !== LessonConfirmStatus::DISPUTED) {
                return '이미 처리한 수업입니다.';
            }

            if ($request->boolean('is_deducted')) {
                $lesson->update(['member_confirm_status' => LessonConfirmStatus::CONFIRMED, 'member_confirm_resolved_at' => now()->format('Y-m-d H:i:s')]);

                return null;
            }

            $ptTicket = $lesson->pt_ticket_id === null ? null : PtTicket::withTrashed()->lockForUpdate()->find($lesson->pt_ticket_id);
            $lesson->update(['status' => LessonStatus::CANCELED]);
            $ptTicket?->decrementRoundsAfter($lesson->round);

            return null;
        });

        if ($rejectedMessage !== null) {
            return $this->failed($rejectedMessage);
        }

        return $this->success(LessonResource::make($lesson->refresh()->load(['centerUser', 'trainer'])));
    }
}
