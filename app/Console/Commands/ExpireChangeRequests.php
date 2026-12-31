<?php

namespace App\Console\Commands;

use App\Enums\NotificationType;
use App\Models\Lesson;
use App\Models\PtBooking;
use App\Services\Notifier;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

class ExpireChangeRequests extends Command
{
    protected $signature = 'pt-bookings:expire-change-requests';

    protected $description = '승인 마감(원래·바꿀 시각 중 이른 수업 30분 전)이 지난 수업 시간 변경 요청을 끝내고 원래 시간을 알린다';

    public function handle(): int
    {
        $until = now()->addMinutes(PtBooking::APPROVAL_DEADLINE_MINUTES)->format('Y-m-d H:i:s');

        // Spring 의 요청 API 가 lesson_requests 에 만든 행이다 (화면의 요청·승인은 Spring, 정기 작업은 이 서버의 cron)
        $ids = DB::table('lesson_requests as r')
            ->join('lessons as l', 'l.id', '=', 'r.lesson_id')
            ->where('r.type', 'RESCHEDULE')
            ->where('r.status', 'PENDING')
            ->where(fn ($query) => $query->where('l.status', '!=', 'SCHEDULED')
                ->orWhere('l.scheduled_started_at', '<=', $until)
                ->orWhere('r.requested_started_at', '<=', $until))
            ->orderBy('r.id')
            ->pluck('r.id');

        foreach ($ids as $id) {
            try {
                DB::transaction(fn () => $this->expire($id));
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        return self::SUCCESS;
    }

    private function expire(int $id): void
    {
        $request = DB::table('lesson_requests')->where('id', $id)->lockForUpdate()->first();

        if ($request?->status !== 'PENDING') {
            return;
        }

        $lesson = Lesson::query()->with(['trainer', 'centerUser.user'])->findOrFail($request->lesson_id);
        $isScheduled = $lesson->getRawOriginal('status') === 'SCHEDULED';
        $isCanceled = $lesson->getRawOriginal('status') === 'CANCELED';

        DB::table('lesson_requests')->where('id', $id)->update([
            'status' => $isCanceled ? 'CANCELED' : 'EXPIRED',
            'decided_at' => now(),
            'updated_at' => now(),
        ]);

        // 수업이 취소됐거나 이미 시작한 요청은 알리지 않는다
        if (!$isScheduled) {
            return;
        }

        $message = '승인 마감이 지나 시간 변경 요청이 끝났어요. 원래 시간 ' . Carbon::parse($lesson->scheduled_started_at)->format('n월 j일 H:i') . '에 수업해요';
        $member = $lesson->centerUser->user;

        if ($member) {
            Notifier::send([$member], NotificationType::LESSON_REQUEST_ANSWERED, $lesson->trainer->name, $message, $lesson);
        }

        $booking = PtBooking::query()->find($request->pt_booking_id);

        if ($booking) {
            Notifier::send([$lesson->trainer], NotificationType::PT_BOOKING_RESCHEDULED, $lesson->centerUser->name, $message, $booking);
        }
    }
}
