<?php

namespace App\Console\Commands;

use App\Enums\PtBookingStatus;
use App\Models\Payment;
use App\Models\PtBooking;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

class CloseUnapprovedBookings extends Command
{
    protected $signature = 'pt-bookings:close-unapproved';

    protected $description = '수업 30분 전까지 승인하지 않은 PT 예약 신청을 끝내고 앱 결제를 취소한다';

    public function handle(): int
    {
        // 결제 취소에 실패한 신청은 시작 시각이 지나도 하루 동안 다시 한다. 그보다 오래된 예전 신청은 건드리지 않는다
        $ptBookings = PtBooking::query()
            ->where('status', PtBookingStatus::PENDING)
            ->where('scheduled_started_at', '>=', now()->subDay()->format('Y-m-d H:i:s'))
            ->where('scheduled_started_at', '<=', now()->addMinutes(PtBooking::APPROVAL_DEADLINE_MINUTES)->format('Y-m-d H:i:s'))
            ->get();

        foreach ($ptBookings as $ptBooking) {
            try {
                DB::transaction(fn () => $ptBooking->reject(true));
            } catch (Throwable $exception) {
                // 실패한 신청은 대기로 남아 다음 실행에서 다시 한다. 나머지 신청은 계속 처리한다
                report($exception);
                Payment::recordRefundFailure($ptBooking, $exception);
            }
        }

        return self::SUCCESS;
    }
}
