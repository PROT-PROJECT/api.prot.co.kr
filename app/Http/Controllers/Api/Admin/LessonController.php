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

/*
 * 수업 관리. 수업은 예약 수락(07)과 대표 등록(11)으로 생겨 등록이 없고, 회차와 이용권 남은 횟수가 수업 행을 세서 지우지 않는다 (없앨 수업은 CANCELED 로 바꾼다).
 * 상태, 늦은 취소 표시, 예정 시각, 메모만 데이터를 바로잡는 용도로 고친다. 공용 PATCH /api/admin/update 는 수업을 막는다
 */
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

        // 목록 헤더 클릭 정렬. 허용 컬럼만 받는다 (LessonRequest 의 order_by)
        $this->sortByRequest($query, $request);

        return LessonResource::collection($query->paginate($request->per_page ?? 10));
    }

    public function show(Lesson $lesson)
    {
        return $this->success(LessonResource::make($this->loadDetail($lesson)));
    }

    /*
     * 회원, 트레이너, 이용권은 바꾸지 않는다. 탈퇴한 트레이너의 진행 중 수업처럼 끝낼 사람이 없는 수업을 여기서 바로잡는다.
     * 회원이 승인 뒤 취소한 수업(신청이 CANCELED)은 상태를 바꾸지 않는다. 되살리면 신청은 취소로 남고 돌려준 무료 체험 이용권은 지운 채 수업만 살아난다.
     * 늦은 취소 표시(is_late_canceled)는 직접 받는다. 지우면 늦은 취소 불이익이 없어진다 (정해야할것 07-17). 보내지 않으면 그대로이고, 취소가 아닌 상태로 바꾸면 지운다.
     * 이용권 횟수를 돌려주거나 다시 쓰게 되면 회차를 맞춘다. 관리자가 취소한 수업은 횟수를 돌려준다
     */
    public function update(LessonRequest $request, Lesson $lesson)
    {
        $result = DB::transaction(function () use ($request, $lesson) {
            // 트레이너 수업 시작, 예약 수락과 같이 트레이너 행을 먼저 잡는다. 그 사이 시작이나 수락이 진행 중 수업을 하나 더 만들거나 같은 시각에 수업을 잡지 않게 한다
            Trainer::withTrashed()->lockForUpdate()->findOrFail($lesson->trainer_id);
            // 이어서 회원 취소와 같은 순서(신청, 이용권, 수업)로 잡는다. 이용권 행은 그 사이 트레이너 수락(07)이 다음 회차를 매기는 것을 막는다
            $ptBooking = $lesson->pt_booking_id === null ? null : PtBooking::query()->lockForUpdate()->findOrFail($lesson->pt_booking_id);
            // 완료로 바꾸면 수업 종료 카드가 대화를 연다. 수락과 같은 순서(트레이너, 신청, 명부 행, 이용권)로 잡는다
            CenterUser::withTrashed()->whereKey($lesson->center_user_id)->lockForUpdate()->first();
            $ptTicket = PtTicket::withTrashed()->lockForUpdate()->findOrFail($lesson->pt_ticket_id);
            $lesson = Lesson::query()->lockForUpdate()->findOrFail($lesson->id);
            // 대표가 등록한 수업은 신청이 없다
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
                // 트레이너앱 수업 진행 화면은 started_at 으로 걸린 시간을 그린다. 시작한 적 없는 수업은 트레이너가 시작해야 한다
                if ($lesson->started_at === null) {
                    return '시작한 적 없는 수업은 진행 중으로 바꿀 수 없습니다.';
                }

                // 트레이너의 진행 중 수업은 센터 상관없이 하나다 (트레이너 수업 시작과 같다)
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

            // 시각을 옮기거나 취소를 되돌린 수업은 트레이너 수락과 같이 그 트레이너의 다른 수업과 겹치지 않아야 한다 (다른 센터 수업 포함)
            $isTimeTaken = $lesson->status !== LessonStatus::CANCELED && (!$wasActive || $lesson->isDirty(['scheduled_started_at', 'scheduled_ended_at']));

            if ($isTimeTaken && Lesson::hasOverlappingOf($lesson->trainer_id, $lesson->scheduled_started_at, $lesson->scheduled_ended_at, $lesson->id)) {
                return Lesson::OVERLAPPING_MESSAGE;
            }

            /*
             * 이용권 확인. 끝나지 않은 수업(예정, 진행 중)은 이용권이 살아 있고(환불, 삭제하지 않음) 기간 안이어야 한다 (관리자 이용권 기간 수정이 기간 밖 예정 수업을 막는 것과 같은 기준).
             * 그래서 예정, 진행 중으로 들어가는 수업(취소, 늦은 취소, 완료에서 되돌림)과 시각을 옮기는 끝나지 않은 수업을 본다. 대표 환불은 예정 수업만 취소해서 환불한 이용권에도 늦은 취소, 완료 수업이 남는다.
             * 다시 횟수를 쓰게 된 수업(취소를 되돌림, 늦은 취소로 둠)은 트레이너 수락과 같이 남은 횟수도 보고, 그 사이 다른 수업이 그 회차를 받았을 수 있어 이용권의 마지막 회차 뒤에 붙인다
             */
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

            // 진행 중으로 되돌린 수업은 끝난 시각을 비운다
            if ($lesson->status === LessonStatus::IN_PROGRESS) {
                $lesson->ended_at = null;
            }

            // 진행 중이 아니게 된 수업이 멈춘 중이었으면 멈춘 시간을 더하고 멈춤을 푼다 (트레이너 수업 종료와 같이 끝난 수업은 paused_at 이 비어 있다)
            if ($lesson->status !== LessonStatus::IN_PROGRESS) {
                $lesson->fill($lesson->getResumedAttributes());
            }

            // 완료로 바꾼 수업은 걸린 시간과 수업일지 미작성 알림(08-G)이 보는 시각을 채운다. 진행 중이던 수업은 지금 끝나고, 시작하지 않은 수업은 예정 시각대로 진행한 것으로 둔다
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
