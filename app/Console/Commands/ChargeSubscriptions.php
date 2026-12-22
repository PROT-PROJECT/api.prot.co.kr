<?php

namespace App\Console\Commands;

use App\Models\CenterSubscription;
use App\Services\SubscriptionBilling;
use Illuminate\Console\Command;
use Throwable;

/*
 * 결제일이 된 센터와 다시 결제할 센터의 이용요금을 결제한다 (고객 답 12-14). 매일 10시에 돈다 (Console\Kernel).
 * 토스페이먼츠는 정해진 날 자동으로 결제해주지 않아 우리 서버가 매일 고른다. 결제하거나 실패하면 다음 시도일(next_charge_on)이 옮겨져 같은 날 다시 돌아도 두 번 결제하지 않는다
 */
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
                // 한 센터에서 난 오류로 다른 센터의 결제가 밀리지 않게 기록만 하고 넘어간다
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
