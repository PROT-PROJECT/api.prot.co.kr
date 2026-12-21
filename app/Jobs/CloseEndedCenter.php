<?php

namespace App\Jobs;

use App\Enums\PtBookingStatus;
use App\Models\Center;
use App\Models\CenterTrainer;
use App\Models\PtBooking;
use App\Services\TossPayments;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Throwable;

class CloseEndedCenter implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public $timeout = 60;

    public $tries = 3;

    public $backoff = 60;

    const HAND_OFF_MARGIN_SECONDS = 5;

    public function __construct(public int $centerId, public int $afterBookingId = 0)
    {
    }

    public function handle(): void
    {
        $startedAt = now();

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

            if ($startedAt->diffInSeconds(now(), true) > $this->timeout - TossPayments::TIMEOUT_SECONDS - self::HAND_OFF_MARGIN_SECONDS) {
                self::dispatch($this->centerId, $lastBookingId);

                return;
            }

            try {
                DB::transaction(fn () => $ptBooking->reject());
            } catch (Throwable $exception) {
                report($exception);
            }

            $lastBookingId = $ptBooking->id;
        }
    }

    private function isCenterUsable(): bool
    {
        return Center::withTrashed()->findOrFail($this->centerId)->isUsable();
    }
}
