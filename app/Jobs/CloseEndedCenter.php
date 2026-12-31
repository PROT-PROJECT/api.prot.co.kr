<?php

namespace App\Jobs;

use App\Enums\PtBookingStatus;
use App\Models\Center;
use App\Models\CenterTrainer;
use App\Models\Payment;
use App\Models\PtBooking;
use App\Services\TossPayments;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Throwable;

/*
 * 이용이 끝난 센터의 뒤처리 (SubscriptionBilling::end 가 커밋 뒤에 넣는다. 설계서 17 이용요금.md). 해지 요청이 토스페이먼츠 환불을 기다리지 않게 큐에서 한다 (sync 큐인 로컬과 테스트는 요청 안에서 바로 돈다).
 *   이 센터가 지금 센터인 트레이너를 이용할 수 있는 다른 소속 센터로 옮긴다
 *   트레이너가 응답하지 않은 PT 예약 신청을 반려하고 신청 때 받은 결제를 전액 환불한다. 이용이 끝나면 트레이너가 수락하거나 반려할 수 없어 회원이 낸 돈이 묶인다
 * 회원, 승인된 예약, 수업, 결제 기록은 지우거나 바꾸지 않는다. 이용이 끝난 센터에서 삭제할 정보와 시점은 고객이 따로 정한다
 * 여러 번 돌아도 남은 것만 처리한다. 환불하지 못한 신청은 대기로 남고 subscriptions:end-canceled 가 다음 날 다시 넣는다.
 * 큐 작업자가 시간 제한에 걸려 작업을 끊지 않게, 환불할 시간이 남지 않으면 남은 신청은 새 작업으로 넘긴다
 */
class CloseEndedCenter implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    // 작업 시간 제한 (초). 큐 작업자(배포 workflow 의 queue:work --timeout=60)와 같게 둔다
    public $timeout = 60;

    // 작업이 실패하면 1분 뒤 다시 한다. 다시 해도 남은 것만 처리한다
    public $tries = 3;

    public $backoff = 60;

    // 남은 신청을 새 작업으로 넘길 때 남기는 여유 (초)
    const HAND_OFF_MARGIN_SECONDS = 5;

    // $afterBookingId: 앞 작업이 넘긴 작업이면 앞 작업이 마지막으로 처리한 신청. 그 뒤의 신청부터 처리한다
    public function __construct(public int $centerId, public int $afterBookingId = 0)
    {
    }

    public function handle(): void
    {
        $startedAt = now();

        // 환불은 토스페이먼츠의 답을 기다려 오래 걸릴 수 있어 트레이너를 먼저 옮긴다
        CenterTrainer::reassignCurrentCentersOf($this->centerId);
        $this->rejectPendingBookings($startedAt);
    }

    private function rejectPendingBookings(Carbon $startedAt): void
    {
        $ptBookings = PtBooking::query()
            ->where('center_id', $this->centerId)
            ->where('status', PtBookingStatus::PENDING)
            ->where('id', '>', $this->afterBookingId)
            ->orderBy('id')
            ->get();
        $lastBookingId = $this->afterBookingId;

        foreach ($ptBookings as $ptBooking) {
            if ($this->isCenterUsable()) {
                return;
            }

            // 신청 하나의 환불이 토스페이먼츠 답을 기다리는 최대 시간만큼 걸려도 시간 제한 안에 끝나지 않으면 남은 신청은 새 작업으로 넘긴다.
            // 새 작업은 이 작업이 처리한 신청 뒤부터 해서, 환불에 실패한 신청을 붙잡고 계속 넘기지 않는다
            if ($startedAt->diffInSeconds(now(), true) > $this->timeout - TossPayments::TIMEOUT_SECONDS - self::HAND_OFF_MARGIN_SECONDS) {
                self::dispatch($this->centerId, $lastBookingId);

                return;
            }

            // 한 신청에서 난 오류(환불 실패, 반려 알림 실패)가 다른 신청의 환불을 막지 않게 기록만 하고 넘어간다
            try {
                DB::transaction(fn () => $ptBooking->reject());
            } catch (Throwable $exception) {
                report($exception);
                Payment::recordRefundFailure($ptBooking, $exception);
            }

            $lastBookingId = $ptBooking->id;
        }
    }

    // 큐가 밀린 사이 대표가 다시 결제했는지
    private function isCenterUsable(): bool
    {
        return Center::withTrashed()->findOrFail($this->centerId)->isUsable();
    }
}
