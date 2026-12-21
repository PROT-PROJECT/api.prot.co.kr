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

class EndCanceledSubscriptions extends Command
{
    protected $signature = 'subscriptions:end-canceled';

    protected $description = '해지하고 결제한 기간이 지난 센터의 이용을 끝낸다';

    public function handle(SubscriptionBilling $billing): int
    {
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
