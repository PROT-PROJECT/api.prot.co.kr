<?php

namespace App\Console\Commands;

use App\Enums\PtBookingStatus;
use App\Enums\SubscriptionStatus;
use App\Jobs\CloseEndedCenter;
use App\Models\CenterSubscription;
use App\Models\PtBooking;
use App\Services\SubscriptionBilling;
use Illuminate\Console\Command;
use Throwable;

/*
 * 해지하고 결제한 기간이 지난 센터의 이용을 끝낸다 (고객 답 12-14). 매일 00:05 에 돈다 (Console\Kernel).
 * 이용이 끝난 센터에 아직 남은 예약 신청(환불하지 못한 신청)도 다시 처리한다 (CloseEndedCenter)
 */
class EndCanceledSubscriptions extends Command
{
    protected $signature = 'subscriptions:end-canceled';

    protected $description = '해지하고 결제한 기간이 지난 센터의 이용을 끝낸다';

    public function handle(SubscriptionBilling $billing): int
    {
        // 오늘 끝낼 센터는 끝낼 때 뒤처리를 넣으므로 이미 끝나 있던 센터만 먼저 고른다
        $retryingCenterIds = CenterSubscription::query()
            ->where('status', SubscriptionStatus::ENDED)
            ->whereIn('center_id', PtBooking::query()->select('center_id')->where('status', PtBookingStatus::PENDING))
            ->pluck('center_id');

        $endingSubscriptionIds = CenterSubscription::query()
            ->whereCancelExpired()
            ->orderBy('id')
            ->pluck('id');

        $tasks = [
            ...$endingSubscriptionIds->map(fn (int $subscriptionId) => fn () => $billing->endCanceled($subscriptionId)),
            ...$retryingCenterIds->map(fn (int $centerId) => fn () => CloseEndedCenter::dispatch($centerId)),
        ];
        $hasFailed = false;

        foreach ($tasks as $task) {
            // 한 센터에서 난 오류로 다른 센터가 밀리지 않게 기록만 하고 넘어간다
            try {
                $task();
            } catch (Throwable $exception) {
                report($exception);
                $hasFailed = true;
            }
        }

        return $hasFailed ? self::FAILURE : self::SUCCESS;
    }
}
