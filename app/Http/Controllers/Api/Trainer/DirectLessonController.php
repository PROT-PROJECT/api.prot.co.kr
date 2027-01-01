<?php

namespace App\Http\Controllers\Api\Trainer;

use App\Enums\LessonStatus;
use App\Enums\NotificationType;
use App\Enums\PtBookingStatus;
use App\Http\Controllers\Api\ApiController;
use App\Models\CenterUser;
use App\Models\Lesson;
use App\Models\PtBooking;
use App\Models\PtTicket;
use App\Models\Trainer;
use App\Services\Notifier;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

// 트레이너가 담당 회원의 수업을 예약 신청 없이 바로 등록한다 (Figma '일정 / 수업 직접 등록')
class DirectLessonController extends ApiController
{
    public function options(int $centerUser)
    {
        $member = $this->getManagedCenterUserOrFail($centerUser);

        $tickets = PtTicket::query()
            ->usableFor($member->id, auth()->id())
            ->where('expired_on', '>=', today()->toDateString())
            // 남은 회차를 모두 예약해 둔 이용권도 보여 줘야 '회차 부족'으로 안내된다
            ->where(fn ($query) => $query
                ->where(fn ($remainingQuery) => $remainingQuery->hasRemaining())
                ->orWhereHas('lessons', fn ($lessonQuery) => $lessonQuery->whereIn('status', [LessonStatus::SCHEDULED, LessonStatus::IN_PROGRESS])))
            ->get()
            ->map(fn (PtTicket $ticket) => [
                'id' => $ticket->id,
                'name' => $ticket->name,
                'lesson_minutes' => $ticket->lesson_minutes,
                'remaining_count' => $ticket->lesson_count - $ticket->getDeductedCount(),
                'bookable_count' => max(0, $ticket->getBookableCount()),
            ]);

        return $this->success([
            'member_name' => $member->name,
            'center_name' => $member->center->name,
            'tickets' => $tickets->values(),
        ]);
    }

    public function store(Request $request, int $centerUser)
    {
        $request->validate([
            'pt_ticket_id' => ['required', 'integer'],
            'scheduled_started_at' => ['required', 'date_format:Y-m-d H:i:s', 'after:now'],
            'memo' => ['nullable', 'string', 'max:' . Lesson::MEMO_MAX_LENGTH],
        ]);

        $member = $this->getManagedCenterUserOrFail($centerUser);

        $result = DB::transaction(function () use ($request, $member) {
            // 예약 수락과 같은 순서(트레이너, 명부 행, 이용권)로 잠근다
            $trainer = Trainer::query()->lockForUpdate()->findOrFail(auth()->id());
            $member = CenterUser::query()->lockForUpdate()->findOrFail($member->id);

            // 확인한 뒤 잠그기 전에 동의 철회(퇴사)가 끝났을 수 있다
            if (!$trainer->canUseCenter($member->center)) {
                return '담당 회원이 아닙니다.';
            }
            $ticket = PtTicket::query()->usableFor($member->id, $trainer->id)->lockForUpdate()->find($request->pt_ticket_id);

            if (!$ticket) {
                return PtBooking::NOT_BOOKABLE_PRODUCT_MESSAGE;
            }

            $startedAt = $request->scheduled_started_at;
            $endedAt = Carbon::parse($startedAt)->addMinutes($ticket->lesson_minutes)->format('Y-m-d H:i:s');

            if (Lesson::hasOverlappingOf($trainer->id, $startedAt, $endedAt)) {
                return Lesson::OVERLAPPING_MESSAGE;
            }

            $isRequested = PtBooking::query()
                ->where('trainer_id', $trainer->id)
                ->where('status', PtBookingStatus::PENDING)
                ->where('scheduled_started_at', '<', $endedAt)
                ->where('scheduled_ended_at', '>', $startedAt)
                ->exists();

            if ($isRequested) {
                return '그 시간에 대기 중인 예약 신청이 있어요. 신청을 먼저 처리해 주세요.';
            }

            // 대기 신청이 쓸 횟수는 남겨 둔다
            if ($ticket->getBookableCount() < 1) {
                return PtBooking::NO_REMAINING_MESSAGE;
            }

            $rejectedMessage = $ticket->getLessonRejectedMessage($startedAt);

            if ($rejectedMessage) {
                return $rejectedMessage;
            }

            $lesson = Lesson::query()->create([
                'center_id' => $member->center_id,
                'center_user_id' => $member->id,
                'trainer_id' => $trainer->id,
                'pt_ticket_id' => $ticket->id,
                'round' => $ticket->getUsedCount() + 1,
                'scheduled_started_at' => $startedAt,
                'scheduled_ended_at' => $endedAt,
                'status' => LessonStatus::SCHEDULED,
                'memo' => $request->memo,
            ]);

            if ($member->user) {
                Notifier::send([$member->user], NotificationType::LESSON_REGISTERED, "{$trainer->name} 트레이너", Carbon::parse($startedAt)->format('n월 j일 H:i') . ' PT 수업이 등록됐어요', $lesson);
            }

            return $lesson;
        });

        return is_string($result) ? $this->failed($result) : $this->success(['id' => $result->id]);
    }

    // 잘못 등록한 수업을 되돌린다. 예약 신청으로 생긴 수업은 여기서 취소하지 않는다
    public function destroy(Lesson $lesson)
    {
        $result = DB::transaction(function () use ($lesson) {
            $trainer = Trainer::query()->lockForUpdate()->findOrFail(auth()->id());
            $lesson = Lesson::query()->lockForUpdate()->findOrFail($lesson->id);

            if ($lesson->trainer_id !== $trainer->id) {
                return Lesson::NOT_MY_LESSON_MESSAGE;
            }

            if ($lesson->pt_booking_id !== null || $lesson->status !== LessonStatus::SCHEDULED || $lesson->scheduled_started_at <= now()->format('Y-m-d H:i:s')) {
                return '직접 등록한 시작 전 수업만 취소할 수 있어요.';
            }

            $lesson->update(['status' => LessonStatus::CANCELED, 'is_late_canceled' => 0]);
            $lesson->ptTicket->decrementRoundsAfter($lesson->round);
            $user = CenterUser::withTrashed()->findOrFail($lesson->center_user_id)->user;

            if ($user) {
                Notifier::send([$user], NotificationType::LESSON_REGISTERED, "{$trainer->name} 트레이너", Carbon::parse($lesson->scheduled_started_at)->format('n월 j일 H:i') . ' PT 수업 등록이 취소됐어요');
            }

            return $lesson;
        });

        return is_string($result) ? $this->failed($result) : $this->success();
    }
}
