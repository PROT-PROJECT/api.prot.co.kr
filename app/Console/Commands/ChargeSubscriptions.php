<?php

namespace App\Console\Commands;

use App\Models\CenterSubscription;
use App\Services\SubscriptionBilling;
use Illuminate\Console\Command;
use Throwable;

class ChargeSubscriptions extends Command
{
    protected $signature = 'subscriptions:charge';

    protected $description = '결제일이 된 센터의 이용요금을 등록한 카드로 결제한다';

    public function handle(SubscriptionBilling $billing): int
    {
        $hasFailed = false;

        CenterSubscription::query()
            ->whereChargeable()
            ->orderBy('id')
            ->pluck('id')
            ->each(function (int $subscriptionId) use ($billing, &$hasFailed) {
                try {
                    $billing->chargeScheduled($subscriptionId);
                } catch (Throwable $exception) {
                    report($exception);
                    $hasFailed = true;
                }
            });

        return $hasFailed ? self::FAILURE : self::SUCCESS;
    }
}
