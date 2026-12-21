<?php

namespace App\Console\Commands;

use App\Exceptions\TossPaymentException;
use App\Models\SubscriptionPayment;
use App\Services\SubscriptionBilling;
use App\Services\TossBilling;
use Illuminate\Console\Command;
use Throwable;

class ConfirmSubscriptionPayments extends Command
{
    protected $signature = 'subscriptions:confirm-payments';

    protected $description = '결과를 모르는 이용요금 결제를 토스페이먼츠에 조회해 끝낸다';

    public function handle(SubscriptionBilling $billing): int
    {
        $hasFailed = false;

        SubscriptionPayment::query()
            ->whereConfirmable()
            ->orderBy('id')
            ->pluck('id')
            ->each(function (int $paymentId) use ($billing, &$hasFailed) {
                try {
                    $billing->confirm($paymentId);
                } catch (Throwable $exception) {
                    if ($exception instanceof TossPaymentException && TossBilling::isResultUnknown($exception)) {
                        return;
                    }

                    report($exception);
                    $hasFailed = true;
                }
            });

        return $hasFailed ? self::FAILURE : self::SUCCESS;
    }
}
