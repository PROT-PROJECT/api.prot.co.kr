<?php

namespace App\Http\Controllers\Api\Admin;

use App\Enums\LessonStatus;
use App\Enums\MessageType;
use App\Enums\NotificationType;
use App\Enums\PtBookingStatus;
use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\LessonRequest;
use App\Http\Resources\LessonResource;
use App\Models\CenterUser;
use App\Models\Conversation;
use App\Models\Lesson;
use App\Models\PtBooking;
use App\Models\PtTicket;
use App\Models\Trainer;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class LessonController extends ApiController
{
    public function index(LessonRequest $request)
    {
        $query = Lesson::query()
            ->with(['centerUser', 'trainer'])
            ->when($request->filled('center_id'), function (Builder $query) use ($request) {
                $query->where('center_id', $request->center_id);
            })
            ->when($request->filled('trainer_id'), function (Builder $query) use ($request) {
                $query->where('trainer_id', $request->trainer_id);
            })
            ->when($request->filled('center_user_id'), function (Builder $query) use ($request) {
                $query->where('center_user_id', $request->center_user_id);
            })
            ->when($request->filled('status'), function (Builder $query) use ($request) {
                $query->where('status', $request->status);
            })
            ->whereWithinDays('scheduled_started_at', $request->started_at, $request->ended_at);

        $this->sortByRequest($query, $request);

        return LessonResource::collection($query->paginate($request->per_page ?? 10));
    }

    public function show(Lesson $lesson)
    {
        return $this->success(LessonResource::make($this->loadDetail($lesson)));
    }

    public function update(LessonRequest $request, Lesson $lesson)
    {
        $result = DB::transaction(function () use ($request, $lesson) {
            Trainer::withTrashed()->lockForUpdate()->findOrFail($lesson->trainer_id);
            $ptBooking = $lesson->pt_booking_id === null ? null : PtBooking::query()->lockForUpdate()->findOrFail($lesson->pt_booking_id);
            // 완료로 바꾸면 수업 종료 카드가 대화를 연다. 수락과 같은 순서(트레이너, 신청, 명부 행, 이용권)로 잡는다
            CenterUser::withTrashed()->whereKey($lesson->center_user_id)->lockForUpdate()->first();
            $ptTicket = PtTicket::withTrashed()->lockForUpdate()->findOrFail($lesson->pt_ticket_id);
            $lesson = Lesson::query()->lockForUpdate()->findOrFail($lesson->id);
            $isCanceledByUser = $ptBooking?->status === PtBookingStatus::CANCELED;

            if ($isCanceledByUser && $request->status !== $lesson->status) {
                return '회원이 취소한 수업은 상태를 바꿀 수 없습니다.';
            }

            $isLateCanceled = $request->filled('is_late_canceled') ? (int) $request->boolean('is_late_canceled') : (int) $lesson->is_late_canceled;

            if ($request->status !== LessonStatus::CANCELED) {
                if ($request->boolean('is_late_canceled')) {
                    return '취소한 수업만 늦은 취소로 둘 수 있습니다.';
                }

                $isLateCanceled = 0;
            }

            if ($request->status === LessonStatus::IN_PROGRESS && $lesson->status !== LessonStatus::IN_PROGRESS) {
                if ($lesson->started_at === null) {
                    return '시작한 적 없는 수업은 진행 중으로 바꿀 수 없습니다.';
                }

                if (Lesson::hasInProgressOf($lesson->trainer_id, $lesson->id)) {
                    return Lesson::IN_PROGRESS_EXISTS_MESSAGE;
                }
            }

            $wasActive = $lesson->status !== LessonStatus::CANCELED;
            $wasUnfinished = in_array($lesson->status, Lesson::UNFINISHED_STATUSES, true);
            $wasUsingTicket = $lesson->usesTicket();

            $lesson->fill([
                'status' => $request->status,
                'is_late_canceled' => $isLateCanceled,
                'scheduled_started_at' => Carbon::parse($request->scheduled_started_at)->format('Y-m-d H:i:s'),
                'scheduled_ended_at' => Carbon::parse($request->scheduled_ended_at)->format('Y-m-d H:i:s'),
            ]);

            $isTimeTaken = $lesson->status !== LessonStatus::CANCELED && (!$wasActive || $lesson->isDirty(['scheduled_started_at', 'scheduled_ended_at']));

            if ($isTimeTaken && Lesson::hasOverlappingOf($lesson->trainer_id, $lesson->scheduled_started_at, $lesson->scheduled_ended_at, $lesson->id)) {
                return Lesson::OVERLAPPING_MESSAGE;
            }

            $isUnfinished = in_array($lesson->status, Lesson::UNFINISHED_STATUSES, true);
            $isReusingTicket = !$wasUsingTicket && $lesson->usesTicket();
            $isEnteringUnfinished = $isUnfinished && (!$wasUnfinished || $isTimeTaken);

            if (($isReusingTicket || $isEnteringUnfinished) && $ptTicket->trashed()) {
                return '삭제한 이용권입니다.';
            }

            if ($isReusingTicket || $isEnteringUnfinished) {
                $rejectedMessage = $ptTicket->getLessonRejectedMessage($lesson->scheduled_started_at, $isUnfinished, $isReusingTicket);

                if ($rejectedMessage) {
                    return $rejectedMessage;
                }
            }

            if ($isReusingTicket) {
                $lesson->round = $ptTicket->getUsedCount() + 1;
            }

            $isRevertedToScheduled = $lesson->isDirty('status') && $lesson->status === LessonStatus::SCHEDULED;

            if ($lesson->isDirty('scheduled_started_at') || $isRevertedToScheduled) {
                $lesson->rescheduled_at = now()->format('Y-m-d H:i:s');
            }

            if ($lesson->status === LessonStatus::IN_PROGRESS) {
                $lesson->ended_at = null;
            }

            if ($lesson->status !== LessonStatus::IN_PROGRESS) {
                $lesson->fill($lesson->getResumedAttributes());
            }

            if ($lesson->status === LessonStatus::COMPLETED && $lesson->isDirty('status')) {
                if ($lesson->started_at === null) {
                    $lesson->started_at = $lesson->scheduled_started_at;
                    $lesson->ended_at = $lesson->scheduled_ended_at;
                } elseif ($lesson->ended_at === null) {
                    $lesson->ended_at = now()->format('Y-m-d H:i:s');
                }
            }

            $lesson->save();

            // 수업 상태나 시작 시각이 바뀌면 기다리던 변경·취소 요청은 끝낸다 (예전 요청이 나중에 승인되지 않게)
            if ($lesson->wasChanged(['status', 'scheduled_started_at'])) {
                DB::table('lesson_requests')->where('lesson_id', $lesson->id)->where('status', 'PENDING')->where('type', '!=', 'RESTORE')
                    ->update(['status' => 'REJECTED', 'reject_reason' => '수업이 바뀌어 요청이 종료됐어요.', 'decided_at' => now(), 'updated_at' => now()]);
            }

            if ($isRevertedToScheduled) {
                $lesson->journal()->delete();
            }

            if ($wasUsingTicket && !$lesson->usesTicket()) {
                $ptTicket->decrementRoundsAfter($lesson->round);

                if ($isCanceledByUser && $ptBooking->pt_product_id !== null) {
                    $ptTicket->returnIfUnusedTrial();
                }
            }

            // 회원 신청내역과 예약 상세는 신청의 시각을 보여 주므로 승인된 신청도 같이 옮긴다. 회원의 1회 변경(rescheduled_at)은 쓰지 않은 것으로 둔다
            if ($ptBooking?->status === PtBookingStatus::ACCEPTED && $lesson->wasChanged(['scheduled_started_at', 'scheduled_ended_at'])) {
                $ptBooking->update($lesson->only(['scheduled_started_at', 'scheduled_ended_at']));
            }

            if ($wasUnfinished && $lesson->status === LessonStatus::CANCELED) {
                $lesson->notifyChanged(NotificationType::LESSON_CANCELED, $lesson->getScheduledLabel() . ((int) $lesson->is_late_canceled === 1 ? ' PT 수업이 취소되어 1회가 차감됐어요' : ' PT 수업이 취소됐어요'));
            } elseif ($lesson->status === LessonStatus::SCHEDULED && $lesson->wasChanged('scheduled_started_at')) {
                $lesson->notifyChanged(NotificationType::LESSON_RESCHEDULED, 'PT 수업 시간이 바뀌었어요 · ' . $lesson->getScheduledLabel());
            } elseif ($lesson->status === LessonStatus::COMPLETED && $lesson->wasChanged('status')) {
                Conversation::sendLessonNotice($lesson, MessageType::LESSON_ENDED);
            }

            return $lesson;
        });

        if (is_string($result)) {
            return $this->failed($result);
        }

        return $this->success(LessonResource::make($this->loadDetail($result->refresh())));
    }

    private function loadDetail(Lesson $lesson): Lesson
    {
        return $lesson->load(['centerUser', 'trainer', 'ptTicket', 'journal']);
    }
}
